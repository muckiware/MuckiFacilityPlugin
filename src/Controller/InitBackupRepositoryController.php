<?php declare(strict_types=1);

namespace MuckiFacilityPlugin\Controller;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\PlatformRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

use MuckiFacilityPlugin\Core\PasswordSource;
use MuckiFacilityPlugin\Core\RepositoryLocation;
use MuckiFacilityPlugin\Core\RepositoryLocationInput;
use MuckiFacilityPlugin\Exception\InvalidRepositoryLocationException;
use MuckiFacilityPlugin\Services\Remote\RepositoryLocationValidator;
use MuckiFacilityPlugin\Entity\BackupPathEntity;
use MuckiFacilityPlugin\Services\Content\BackupRepository as BackupRepositoryService;
use MuckiFacilityPlugin\Services\Content\DatabaseConnectionRepository;
use MuckiFacilityPlugin\Entity\BackupRepositorySettings;

#[Route(defaults: ['_routeScope' => ['api']])]
class InitBackupRepositoryController extends AbstractController
{
    private const DEFAULT_PASSWORD_SOURCE = PasswordSource::ENCRYPTED;

    /**
     * @internal
     */
    public function __construct(
        protected BackupRepositoryService $backupRepositoryService,
        protected DatabaseConnectionRepository $databaseConnectionRepository,
        protected RepositoryLocationValidator $repositoryLocationValidator
    )
    {}

    /**
     * Legt das restic-Repository an und speichert erst danach den Datensatz.
     *
     * Reihenfolge ist Absicht:
     * 1. Eingaben pruefen,
     * 2. Passwort in die Speicherform bringen — schlaegt hier MUWA_FACILITY_SECRET fehl,
     *    ist noch nichts passiert,
     * 3. `restic init`,
     * 4. Datensatz schreiben.
     *
     * Dadurch entsteht kein Repository-Eintrag ohne zugehoeriges restic-Repository und kein
     * restic-Repository, dessen Passwort sich nicht ablegen laesst.
     *
     * @throws WriteException|\Exception
     */
    #[Route(
        path: '/api/_action/muwa/backup/repository/init',
        name: 'api.action.muwa.backup.repository.init',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_backup_repository:create']],
        methods: ['POST']
    )]
    public function initRepository(RequestDataBag $requestDataBag, Context $context): JsonResponse
    {
        try {
            $location = $this->repositoryLocationValidator->validate(
                (string) $requestDataBag->get('id'),
                $requestDataBag->all()
            );
        } catch (InvalidRepositoryLocationException $exception) {
            return $this->locationError($exception);
        }

        $this->assertValidInput($requestDataBag, $location);

        // Pre-/Post-Backup-Kommandos werden beim Anlegen validiert und verlangen das
        // eigene Hochrisiko-Recht (Security-Finding S-02). Ohne konfiguriertes Kommando
        // aendert sich das bestehende Verhalten nicht.
        try {
            $hookConfiguration = BackupRepositoryService::extractHookConfiguration($requestDataBag);
        } catch (\InvalidArgumentException $exception) {
            throw new \Exception('Invalid backup command configuration: ' . $exception->getMessage());
        }
        if ($hookConfiguration !== null && !$context->isAllowed('muwa_backup_repository:execute_commands')) {
            return new JsonResponse(array(
                'errors' => array(array(
                    'code' => 'MUWA_MISSING_PRIVILEGE',
                    'detail' => 'Missing privilege muwa_backup_repository:execute_commands',
                )),
            ), JsonResponse::HTTP_FORBIDDEN);
        }

        $repositoryInitInputs = $this->createRepositoryInitInputs($requestDataBag, $location);

        $storedPassword = $this->backupRepositoryService->prepareStoredPassword(
            $repositoryInitInputs->getRepositoryPassword(),
            self::DEFAULT_PASSWORD_SOURCE
        );

        try {
            $initResult = $this->backupRepositoryService->initRepository($repositoryInitInputs);
        } catch (\Exception $e) {
            throw new \Exception('Backup repository could not be initialized. Message: '.$e->getMessage());
        }

        $this->backupRepositoryService->createBackupRepository(
            $repositoryInitInputs,
            $storedPassword,
            self::DEFAULT_PASSWORD_SOURCE
        );

        return new JsonResponse(array(
            'success' => true,
            'message' => 'Backup repository initialized',
            'data' => $initResult
        ));
    }

    /**
     * @throws \Exception
     */
    protected function assertValidInput(RequestDataBag $requestDataBag, ?RepositoryLocationInput $location = null): void
    {
        // SFTP/S3: the path lives on another host and was checked by the location validator; the restore path
        // stays local and keeps its rules.
        $isLocal = $location === null || $location->location === RepositoryLocation::LOCAL;

        if(!Uuid::isValid((string) $requestDataBag->get('id'))) {
            throw new \Exception('Missing or invalid backup repository id');
        }

        if(trim((string) $requestDataBag->get('name')) === '') {
            throw new \Exception('Name must not be empty');
        }

        if($isLocal && trim((string) $requestDataBag->get('repositoryPath')) === '') {
            throw new \Exception('Repository path must not be empty');
        }

        if($isLocal && !$this->checkInputPaths($requestDataBag)) {
            throw new \Exception('Repository path and restore path must be different');
        }

        if(trim((string) $requestDataBag->get('repositoryPassword')) === '') {
            throw new \Exception('Repository password must not be empty');
        }

        if(!$this->checkPassword($requestDataBag)) {
            throw new \Exception('Passwords does not match');
        }

        // Checked before `restic init`, otherwise the record write fails on the foreign key
        // after the restic repository already exists.
        $databaseConnectionId = (string) $requestDataBag->get('databaseConnectionId', '');
        if(
            Uuid::isValid($databaseConnectionId)
            && $this->databaseConnectionRepository->getById($databaseConnectionId) === null
        ) {
            throw new \Exception('Database connection not found');
        }
    }

    public function checkPassword(RequestDataBag $requestDataBag): bool
    {
        $password = $requestDataBag->get('repositoryPassword');
        $repeatPassword = $requestDataBag->get('repositoryRepeatPassword');

        if($password !== $repeatPassword) {
            return false;
        }
        return true;
    }

    public function checkInputPaths(RequestDataBag $requestDataBag): bool
    {
        $repositoryPath = $requestDataBag->get('repositoryPath');
        $restorePath = $requestDataBag->get('restorePath');
        if($repositoryPath === $restorePath) {
            return false;
        }
        return true;
    }

    /**
     * Fuellt das DTO vollstaendig.
     *
     * BackupRepositorySettings hat typisierte Properties ohne Defaultwerte — ein spaeterer
     * Getter auf ein nicht gesetztes Feld waere ein \Error. Deshalb werden hier alle Felder
     * belegt, die in den Datensatz wandern.
     */
    public function createRepositoryInitInputs(
        RequestDataBag $requestDataBag,
        ?RepositoryLocationInput $location = null
    ): BackupRepositorySettings
    {
        $repositoryInitInputs = new BackupRepositorySettings();

        $repositoryInitInputs->setBackupRepositoryId((string) $requestDataBag->get('id'));
        $repositoryInitInputs->setActive((bool) $requestDataBag->get('active', false));
        $repositoryInitInputs->setName((string) $requestDataBag->get('name'));
        $repositoryInitInputs->setBackupType((string) $requestDataBag->get('type', ''));
        $repositoryInitInputs->setRepositoryPath((string) $requestDataBag->get('repositoryPath'));
        if($location !== null) {
            if($location->repositoryPath !== null) {
                $repositoryInitInputs->setRepositoryPath($location->repositoryPath);
            }
            $repositoryInitInputs->setLocation($location->location);
            $repositoryInitInputs->setSshConnectionId($location->sshConnectionId);
            $repositoryInitInputs->setS3ConnectionId($location->s3ConnectionId);
            $repositoryInitInputs->setS3Bucket($location->s3Bucket);
        }
        $repositoryInitInputs->setRepositoryPassword((string) $requestDataBag->get('repositoryPassword'));
        $repositoryInitInputs->setRestorePath((string) $requestDataBag->get('restorePath', ''));
        $repositoryInitInputs->setForgetDaily((int) $requestDataBag->get('forgetDaily', 0));
        $repositoryInitInputs->setForgetWeekly((int) $requestDataBag->get('forgetWeekly', 0));
        $repositoryInitInputs->setForgetMonthly((int) $requestDataBag->get('forgetMonthly', 0));
        $repositoryInitInputs->setForgetYearly((int) $requestDataBag->get('forgetYearly', 0));
        $repositoryInitInputs->setPreBackupCommandType((string) $requestDataBag->get('preBackupCommandType', 'none'));
        $repositoryInitInputs->setPreBackupCommand(trim((string) $requestDataBag->get('preBackupCommand', '')));
        $repositoryInitInputs->setPreBackupCommandArguments(trim((string) $requestDataBag->get('preBackupCommandArguments', '')));
        $repositoryInitInputs->setPreBackupFailOnError((bool) $requestDataBag->get('preBackupFailOnError', true));
        $repositoryInitInputs->setPostBackupCommandType((string) $requestDataBag->get('postBackupCommandType', 'none'));
        $repositoryInitInputs->setPostBackupCommand(trim((string) $requestDataBag->get('postBackupCommand', '')));
        $repositoryInitInputs->setPostBackupCommandArguments(trim((string) $requestDataBag->get('postBackupCommandArguments', '')));
        $repositoryInitInputs->setPostBackupFailOnError((bool) $requestDataBag->get('postBackupFailOnError', true));
        $repositoryInitInputs->setBackupPaths($this->createBackupPaths($requestDataBag));

        $dbDumpPath = trim((string) $requestDataBag->get('dbDumpPath', ''));
        $repositoryInitInputs->setDbDumpPath($dbDumpPath === '' ? null : $dbDumpPath);

        $databaseConnectionId = (string) $requestDataBag->get('databaseConnectionId', '');
        $repositoryInitInputs->setDatabaseConnectionId(
            Uuid::isValid($databaseConnectionId) ? $databaseConnectionId : null
        );

        $hostName = trim((string) $requestDataBag->get('hostname', ''));
        if($hostName !== '') {
            $repositoryInitInputs->setHostName($hostName);
        }

        return $repositoryInitInputs;
    }

    protected function locationError(InvalidRepositoryLocationException $exception): JsonResponse
    {
        $overlap = $exception->getOverlappingRepositoryName();
        $error = array(
            'code' => $overlap === null ? 'MUWA_INVALID_REPOSITORY_LOCATION' : 'MUWA_REMOTE_TARGET_OVERLAP',
            'detail' => $exception->getMessage(),
        );
        if($overlap !== null) {
            $error['meta'] = array('repositoryName' => $overlap);
        }

        return new JsonResponse(array('errors' => array($error)), JsonResponse::HTTP_BAD_REQUEST);
    }

    /**
     * @return array<int, BackupPathEntity>
     */
    protected function createBackupPaths(RequestDataBag $requestDataBag): array
    {
        $backupPathsInput = $requestDataBag->get('backupPaths');
        if(!$backupPathsInput instanceof RequestDataBag) {
            return [];
        }

        $backupPaths = [];
        /** @var RequestDataBag $backupPath */
        foreach ($backupPathsInput->getIterator() as $backupPath) {

            $backupPathEntity = new BackupPathEntity();
            $backupPathEntity->setId((string) $backupPath->get('id'));
            $backupPathEntity->setBackupPath((string) $backupPath->get('backupPath'));
            $backupPathEntity->setCompress((bool) $backupPath->get('compress', false));
            $backupPathEntity->setPosition((int) $backupPath->get('position', 0));
            $backupPathEntity->setIsDefault((bool) $backupPath->get('isDefault', false));

            $backupPaths[] = $backupPathEntity;
        }

        return $backupPaths;
    }
}
