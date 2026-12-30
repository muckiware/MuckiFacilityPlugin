<?php declare(strict_types=1);
/**
 * MuckiFacilityPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiFacility
 * @copyright  Copyright (c) 2024-2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiFacilityPlugin\Controller;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\PlatformRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

use MuckiRestic\Service\SshProbe;

use MuckiFacilityPlugin\Exception\InvalidSshConnectionException;
use MuckiFacilityPlugin\Exception\UnresolvableSshKeyException;
use MuckiFacilityPlugin\Services\Content\SshConnectionRepository;
use MuckiFacilityPlugin\Services\Mirror\ErrorSanitizer;
use MuckiFacilityPlugin\Services\Remote\RemoteCredentialFiles;

/**
 * Save, host key scan and test of SSH connections. The private key is never part of a response.
 */
#[Route(defaults: ['_routeScope' => ['api']])]
class SshConnectionController extends AbstractController
{
    public const ERROR_CODE = 'MUWA_INVALID_SSH_CONNECTION';

    /**
     * @internal
     */
    public function __construct(
        protected SshConnectionRepository $sshConnectionRepository,
        protected SshProbe $sshProbe,
        protected RemoteCredentialFiles $credentialFiles
    )
    {}

    /**
     * privateKey/host fields are WriteProtected, hence an own action route instead of the generic entity API.
     */
    #[Route(
        path: '/api/_action/muwa/ssh-connection/save',
        name: 'api.action.muwa.ssh_connection.save',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_ssh_connection:update']],
        methods: ['POST']
    )]
    public function save(RequestDataBag $requestDataBag, Context $context): JsonResponse
    {
        $input = $requestDataBag->all();

        try {
            $id = $this->sshConnectionRepository->extractId($input);
            $input['id'] = $id;

            if (
                $this->sshConnectionRepository->getById($id) === null
                && !$context->isAllowed('muwa_ssh_connection:create')
            ) {
                return new JsonResponse(
                    ['errors' => [[
                        'code' => 'MUWA_MISSING_PRIVILEGE',
                        'detail' => 'Missing privilege muwa_ssh_connection:create',
                    ]]],
                    JsonResponse::HTTP_FORBIDDEN
                );
            }

            $this->sshConnectionRepository->save($input, $context);
        } catch (InvalidSshConnectionException $exception) {
            return $this->invalidResponse($exception);
        }

        return new JsonResponse(['success' => true, 'id' => $id]);
    }

    /**
     * Reads the host keys a server offers so the user can confirm their fingerprints. Stores nothing.
     */
    #[Route(
        path: '/api/_action/muwa/ssh-connection/scan-host-key',
        name: 'api.action.muwa.ssh_connection.scan_host_key',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_ssh_connection:update']],
        methods: ['POST']
    )]
    public function scanHostKey(RequestDataBag $requestDataBag): JsonResponse
    {
        try {
            $endpoint = $this->sshConnectionRepository->validateEndpoint($requestDataBag->all());
        } catch (InvalidSshConnectionException $exception) {
            return $this->invalidResponse($exception);
        }

        try {
            $lines = $this->sshProbe->scanHostKeys($endpoint['host'], $endpoint['port']);
            $keys = [];
            foreach ($lines as $line) {
                $keys[] = [
                    'line' => $line,
                    'fingerprint' => $this->sshProbe->fingerprint($line),
                    'type' => $this->keyType($line),
                ];
            }
        } catch (\Throwable $exception) {
            return new JsonResponse(['success' => false, 'message' => ErrorSanitizer::sanitize($exception), 'keys' => []]);
        }

        return new JsonResponse(['success' => true, 'keys' => $keys]);
    }

    /**
     * Tests either a stored connection (only "id") or unsaved form values against the confirmed host key.
     * A failing connection is a regular result: HTTP 200 with success=false.
     */
    #[Route(
        path: '/api/_action/muwa/ssh-connection/test',
        name: 'api.action.muwa.ssh_connection.test',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_ssh_connection:update']],
        methods: ['POST']
    )]
    public function testConnection(RequestDataBag $requestDataBag): JsonResponse
    {
        $input = $requestDataBag->all();
        $key = '';

        try {
            $stored = $this->sshConnectionRepository->getById($this->sshConnectionRepository->extractId($input));
            $connection = $this->sshConnectionRepository->buildTransient($input, $stored);

            $hostKey = (string) $connection->getHostKey();
            if (trim($hostKey) === '') {
                return $this->failure('Confirm the host key first');
            }

            $key = $this->sshConnectionRepository->resolvePrivateKey($connection);
            $keyPath = $this->credentialFiles->write($key);
            $knownHostsPath = $this->credentialFiles->write($hostKey . "\n");

            $result = $this->sshProbe->testConnection(
                $connection->getHost(),
                $connection->getPort(),
                $connection->getUsername(),
                $keyPath,
                $knownHostsPath
            );
        } catch (InvalidSshConnectionException $exception) {
            return $this->invalidResponse($exception);
        } catch (UnresolvableSshKeyException $exception) {
            return $this->failure($exception->getMessage());
        } catch (\Throwable $exception) {
            return $this->failure(ErrorSanitizer::sanitize(
                $exception,
                $key,
                is_string($input['privateKey'] ?? null) ? $input['privateKey'] : '',
                ...$this->credentialFiles->getSecrets()
            ));
        } finally {
            $this->credentialFiles->release();
        }

        return new JsonResponse([
            'success' => $result->isSuccess(),
            'message' => $result->getMessage(),
            'hostKeyMismatch' => $result->isHostKeyMismatch(),
        ]);
    }

    protected function failure(string $message): JsonResponse
    {
        return new JsonResponse(['success' => false, 'message' => $message, 'hostKeyMismatch' => false]);
    }

    protected function keyType(string $knownHostsLine): string
    {
        $fields = preg_split('/\s+/', trim($knownHostsLine)) ?: [];
        if (isset($fields[0]) && str_starts_with($fields[0], '@')) {
            array_shift($fields);
        }

        return $fields[1] ?? '';
    }

    protected function invalidResponse(InvalidSshConnectionException $exception): JsonResponse
    {
        return new JsonResponse(
            ['errors' => [['code' => self::ERROR_CODE, 'detail' => $exception->getMessage()]]],
            JsonResponse::HTTP_BAD_REQUEST
        );
    }
}
