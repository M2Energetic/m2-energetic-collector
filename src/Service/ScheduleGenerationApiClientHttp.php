<?php

declare(strict_types=1);

namespace Energetic\M2EnergeticCollector\Service;

use Energetic\M2Energetic\Provider\ConfigProvider;
use RuntimeException;

class ScheduleGenerationApiClientHttp implements ScheduleGenerationApiClient
{
    private const API_ORIGIN = 'https://energetic.scors.net';
    private const HTTP_TIMEOUT = 30;
    private const DOWNLOAD_TIMEOUT = 300;
    private const MAX_RESULT_ARCHIVE_BYTES = 100 * 1024 * 1024;

    /**
     * @var ConfigProvider
     */
    private $configProvider;

    /**
     * @var ScheduleGenerationTransportInterface
     */
    private $curl;

    /**
     * @var string
     */
    private $apiOrigin;

    public function __construct(
        ConfigProvider $configProvider,
        ScheduleGenerationTransportInterface $curl,
        $apiOrigin = self::API_ORIGIN
    )
    {
        $this->configProvider = $configProvider;
        $this->curl = $curl;
        $this->apiOrigin = rtrim((string) $apiOrigin, '/');
    }

    public function createScheduleJob($idempotencyKey)
    {
        return $this->requestJson(
            'POST',
            '/api/schedules',
            '{}',
            ['Idempotency-Key' => $idempotencyKey],
            'Schedule job creation'
        );
    }

    public function uploadSamplesArchive($uploadUrl, array $uploadFields, $archivePath, $uploadMethod = 'POST')
    {
        if (is_string($uploadUrl) && 0 === strpos($uploadUrl, '/')) {
            $uploadUrl = $this->apiOrigin . $uploadUrl;
        }
        if ('PUT' === $uploadMethod
            && !$this->isEnergeticApiUrl($uploadUrl)
            && !$this->isLocalDevelopmentUploadUrl($uploadUrl)
        ) {
            throw new RuntimeException('Development samples upload URL must use the energetic-web API origin.');
        }
        if ('POST' === $uploadMethod && !$this->isS3Url($uploadUrl)) {
            throw new RuntimeException('Samples upload URL must use an AWS S3 HTTPS origin and POST method.');
        }
        if (!is_file($archivePath) || !is_readable($archivePath)) {
            throw new RuntimeException('Samples archive is not readable.');
        }
        if (filesize($archivePath) > self::MAX_RESULT_ARCHIVE_BYTES) {
            throw new RuntimeException('Samples archive exceeds 100 MiB.');
        }
        if (!is_array($uploadFields) || !$uploadFields) {
            throw new RuntimeException('Upload form fields are missing.');
        }

        if ('PUT' === $uploadMethod) {
            $this->validateUploadHeaders($uploadFields);
            $archiveContents = file_get_contents($archivePath);
            if (false === $archiveContents) {
                throw new RuntimeException('Could not read samples archive.');
            }
            $this->requestRaw(
                'PUT',
                $uploadUrl,
                $archiveContents,
                $uploadFields,
                [204],
                self::HTTP_TIMEOUT,
                'Development samples upload'
            );

            return;
        }
        if ('POST' !== $uploadMethod || !$this->isS3Url($uploadUrl)) {
            throw new RuntimeException('Samples upload URL must use an AWS S3 HTTPS origin and POST method.');
        }

        $boundary = '----M2Energetic' . bin2hex(random_bytes(24));
        $body = '';
        foreach ($uploadFields as $name => $value) {
            if (!is_string($name) || !is_scalar($value)) {
                throw new RuntimeException('Upload form fields must have scalar names and values.');
            }
            $body .= '--' . $boundary . "\r\n";
            $body .= 'Content-Disposition: form-data; name="' . $this->escapeFormValue($name) . "\"\r\n\r\n";
            $body .= (string) $value . "\r\n";
        }

        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Disposition: form-data; name=\"file\"; filename=\"samples.zip\"\r\n";
        $body .= "Content-Type: application/zip\r\n\r\n";
        $body .= file_get_contents($archivePath);
        $body .= "\r\n--" . $boundary . "--\r\n";

        $this->requestRaw(
            'POST',
            $uploadUrl,
            $body,
            ['Content-Type' => 'multipart/form-data; boundary=' . $boundary],
            [200, 201, 204],
            self::HTTP_TIMEOUT,
            'S3 samples upload'
        );
    }

    public function completeScheduleJob($jobId)
    {
        $response = $this->requestRaw(
            'POST',
            $this->apiOrigin . '/api/schedules/' . rawurlencode($jobId) . '/complete',
            '{}',
            [],
            [200, 201, 202, 503],
            self::HTTP_TIMEOUT,
            'Schedule job completion'
        );
        $decoded = json_decode($response['body'], true);
        if (JSON_ERROR_NONE !== json_last_error() || !is_array($decoded)) {
            throw new RuntimeException('energetic-web returned invalid JSON.');
        }

        if (503 === $response['status']) {
            if (($decoded['job_id'] ?? null) !== $jobId
                || 'queued' !== ($decoded['status'] ?? null)
                || 'The job is queued, but dispatch has not been confirmed.' !== ($decoded['message'] ?? null)
            ) {
                $message = isset($decoded['message'])
                    ? (string) $decoded['message']
                    : 'Schedule job completion returned an unexpected HTTP 503 response.';
                throw new RuntimeException($message);
            }

            $decoded['_dispatch_pending'] = true;
        }

        return $decoded;
    }

    public function getScheduleJob($jobId)
    {
        return $this->requestJson(
            'GET',
            '/api/schedules/' . rawurlencode($jobId),
            null,
            [],
            'Schedule job status check'
        );
    }

    public function getScheduleResult($jobId)
    {
        return $this->requestJson(
            'GET',
            '/api/schedules/' . rawurlencode($jobId) . '/result',
            null,
            [],
            'Schedule result request'
        );
    }

    public function downloadScheduleResult($downloadUrl, $destinationPath)
    {
        if (is_string($downloadUrl) && 0 === strpos($downloadUrl, '/')) {
            $downloadUrl = $this->apiOrigin . $downloadUrl;
        }
        $response = $this->requestRaw(
            'GET',
            $downloadUrl,
            null,
            [],
            [200],
            self::DOWNLOAD_TIMEOUT,
            'Schedule result download'
        );
        if (strlen($response['body']) > self::MAX_RESULT_ARCHIVE_BYTES) {
            throw new RuntimeException('Schedule result archive exceeds 100 MiB.');
        }

        $directory = dirname($destinationPath);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('Could not create temporary result directory.');
        }
        if (false === file_put_contents($destinationPath, $response['body'], LOCK_EX)) {
            throw new RuntimeException('Could not save schedule result archive.');
        }
    }

    private function requestJson($method, $path, $body = null, array $headers = [], $operation = 'Energetic API request')
    {
        $response = $this->requestRaw(
            $method,
            $this->apiOrigin . $path,
            $body,
            $headers,
            [200, 201, 202],
            self::HTTP_TIMEOUT,
            $operation
        );
        $decoded = json_decode($response['body'], true);
        if (JSON_ERROR_NONE !== json_last_error() || !is_array($decoded)) {
            throw new RuntimeException('energetic-web returned invalid JSON.');
        }

        return $decoded;
    }

    private function requestRaw(
        $method,
        $url,
        $body = null,
        array $headers = [],
        array $expectedStatuses = [200],
        $timeout = self::HTTP_TIMEOUT,
        $operation = 'Energetic HTTP request'
    )
    {
        if (!is_string($url) || '' === $url) {
            throw new RuntimeException('Request URL is empty.');
        }
        if (!$this->isAllowedRemoteUrl($url)) {
            throw new RuntimeException('Request URL must use the energetic-web API or AWS S3 HTTPS origin.');
        }

        $requestHeaders = [];
        if ($this->isEnergeticApiUrl($url)) {
            $apiKey = $this->configProvider->getApiKey();
            if (!is_string($apiKey) || '' === trim($apiKey)) {
                throw new RuntimeException('Missing energetic/api_key in env.php.');
            }
            $requestHeaders['Accept'] = 'application/json';
            $requestHeaders['X-Energetic-Api-Key'] = $apiKey;
            if ('PUT' === $method) {
                $requestHeaders = array_merge($requestHeaders, $headers);
                $headers = [];
            }
        } elseif (!$this->isS3Url($url)) {
            throw new RuntimeException('Request URL must use the energetic-web API or AWS S3 HTTPS origin.');
        } elseif ('POST' === $method) {
            $requestHeaders['Content-Type'] = 'application/zip';
        }
        $this->curl->setTimeout($timeout);
        $this->curl->setHeaders(array_merge($requestHeaders, $headers));
        if ('GET' === $method && null === $body) {
            $this->curl->get($url);
        } elseif ('POST' === $method) {
            $this->curl->post($url, null === $body ? '' : $body);
        } elseif ('PUT' === $method && null !== $body) {
            $this->curl->put($url, $body);
        } else {
            throw new RuntimeException(sprintf('Unsupported HTTP method: %s', $method));
        }

        $status = (int) $this->curl->getStatus();
        $response = (string) $this->curl->getBody();
        if (!in_array($status, $expectedStatuses, true)) {
            $details = json_decode($response, true);
            $message = is_array($details) && isset($details['message'])
                ? (string) $details['message']
                : sprintf(
                    '%s returned HTTP %d.',
                    $operation,
                    $status
                );
            throw new RuntimeException($message);
        }
        return ['status' => $status, 'body' => $response];
    }

    private function isAllowedRemoteUrl($url)
    {
        return $this->isEnergeticApiUrl($url) || $this->isS3Url($url);
    }

    private function isEnergeticApiUrl($url)
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);
        $path = parse_url($url, PHP_URL_PATH);
        $apiHost = parse_url($this->apiOrigin, PHP_URL_HOST);

        return 'https' === strtolower((string) $scheme)
            && is_string($host)
            && is_string($apiHost)
            && 0 === strcasecmp($host, $apiHost)
            && is_string($path)
            && ('/api/schedules' === $path
                || 0 === strpos($path, '/api/schedules/'));
    }

    private function isLocalDevelopmentUploadUrl($url)
    {
        return 'http' === strtolower((string) parse_url($url, PHP_URL_SCHEME))
            && '127.0.0.1' === parse_url($url, PHP_URL_HOST)
            && 'development-upload' === parse_url($url, PHP_URL_USER)
            && false !== strpos((string) parse_url($url, PHP_URL_PATH), '/api/schedules/');
    }

    private function isS3Url($url)
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);

        return 'https' === strtolower((string) $scheme)
            && is_string($host)
            && (bool) preg_match(
                '/^(?:[a-z0-9][a-z0-9.-]*\.)?s3(?:[.-][a-z0-9-]+)?\.amazonaws\.com$/i',
                $host
            );
    }

    private function validateUploadHeaders(array $headers)
    {
        if (!isset($headers['Content-Type'])
            || 'application/zip' !== strtolower((string) $headers['Content-Type'])
        ) {
            throw new RuntimeException('Development samples upload requires Content-Type: application/zip.');
        }
    }

    private function escapeFormValue($value)
    {
        return str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], (string) $value);
    }
}
