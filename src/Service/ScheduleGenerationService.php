<?php

declare(strict_types=1);

namespace PCODE\M2EnergeticCollector\Service;

use Magento\Framework\App\Filesystem\DirectoryList;
use PCODE\M2Energetic\Provider\ConfigProvider;
use RuntimeException;


class ScheduleGenerationService
{
    private const SAMPLE_DIRECTORY = 'energetic/samples';
    private const CUSTOM_SCHEDULE_DIRECTORY = 'energetic/schedules/custom';
    private const MAX_UNCHANGED_STATUS_POLLS = 3;
    private const MAX_STATUS_POLLS = 360;
    private const MAX_ARCHIVE_COMPRESSED_BYTES = 100 * 1024 * 1024;
    private const MAX_ARCHIVE_UNCOMPRESSED_BYTES = 512 * 1024 * 1024;
    private const MAX_ARCHIVE_ENTRIES = 10000;

    /**
     * @var DirectoryList
     */
    private $directoryList;

    /**
     * @var ConfigProvider
     */
    private $configProvider;

    /**
     * @var ScheduleGenerationApiClient
     */
    private $apiClient;

    public function __construct(
        DirectoryList $directoryList,
        ConfigProvider $configProvider,
        ScheduleGenerationApiClient $apiClient
    ) {
        $this->directoryList = $directoryList;
        $this->configProvider = $configProvider;
        $this->apiClient = $apiClient;
    }

    public function generate(
        $jobId = null,
        $pollIntervalSeconds = 10,
        $maxPolls = self::MAX_STATUS_POLLS,
        $maxUnchangedPolls = self::MAX_UNCHANGED_STATUS_POLLS
    )
    {
        if (null === $this->configProvider->getApiKey()) {
            throw new RuntimeException('Missing energetic/api_key in env.php.');
        }
        $varPath = $this->directoryList->getPath(DirectoryList::VAR_DIR);
        $customSchedulePath = $varPath . '/' . self::CUSTOM_SCHEDULE_DIRECTORY;
        $temporaryDirectory = $varPath . '/energetic/schedule-generation';
        $this->ensureDirectory($temporaryDirectory);
        $initialJob = null;

        if (null === $jobId || '' === $jobId) {
            $archivePath = $temporaryDirectory . '/samples-' . bin2hex(random_bytes(8)) . '.zip';
            try {
                $this->createSamplesArchive($varPath . '/' . self::SAMPLE_DIRECTORY, $archivePath);
                $job = $this->apiClient->createScheduleJob(bin2hex(random_bytes(16)));
                $jobId = $this->requireJobId($job);
                if (($job['status'] ?? null) === 'awaiting_upload') {
                    $uploadUrl = $job['upload_url'] ?? null;
                    $uploadMethod = $job['upload_method'] ?? null;
                    $uploadFields = 'PUT' === $uploadMethod
                        ? ($job['upload_headers'] ?? null)
                        : ($job['upload_fields'] ?? null);
                    if (!is_array($uploadFields)
                        || !is_string($uploadUrl)
                        || '' === $uploadUrl
                        || !in_array($uploadMethod, ['POST', 'PUT'], true)
                    ) {
                        throw new RuntimeException('Schedule API returned an incomplete upload contract.');
                    }
                    try {
                        $this->apiClient->uploadSamplesArchive(
                            $uploadUrl,
                            $uploadFields,
                            $archivePath,
                            $uploadMethod
                        );
                        $initialJob = $this->apiClient->completeScheduleJob($jobId);
                        $this->requireMatchingJobId($initialJob, $jobId);
                    } catch (\Throwable $exception) {
                        throw $this->addResumeInstructions($jobId, $exception);
                    }
                } else {
                    $initialJob = $job;
                    if ('queued' === ($initialJob['status'] ?? null)) {
                        $initialJob = $this->apiClient->completeScheduleJob($jobId);
                        $this->requireMatchingJobId($initialJob, $jobId);
                    }
                }
            } finally {
                if (is_file($archivePath)) {
                    unlink($archivePath);
                }
            }
        } else {
            $this->validateJobId($jobId);
            try {
                $initialJob = $this->apiClient->getScheduleJob($jobId);
                $this->requireMatchingJobId($initialJob, $jobId);
                if ('queued' === ($initialJob['status'] ?? null)) {
                    $initialJob = $this->apiClient->completeScheduleJob($jobId);
                    $this->requireMatchingJobId($initialJob, $jobId);
                }
            } catch (\Throwable $exception) {
                throw $this->addResumeInstructions($jobId, $exception);
            }
        }

        try {
            $job = $this->waitForCompletion(
                $jobId,
                $pollIntervalSeconds,
                $maxPolls,
                $maxUnchangedPolls,
                $initialJob
            );
            $result = $this->apiClient->getScheduleResult($jobId);
            $downloadUrl = $result['download_url'] ?? null;
            if (!is_string($downloadUrl) || '' === $downloadUrl) {
                throw new RuntimeException('Schedule API returned an invalid result download URL.');
            }

            $resultArchivePath = $temporaryDirectory . '/schedules-' . $jobId . '-' . bin2hex(random_bytes(6)) . '.zip';
            try {
                $this->apiClient->downloadScheduleResult($downloadUrl, $resultArchivePath);
                $this->extractSchedules($resultArchivePath, $customSchedulePath);
            } finally {
                if (is_file($resultArchivePath)) {
                    unlink($resultArchivePath);
                }
            }
        } catch (\Throwable $exception) {
            throw $this->addResumeInstructions($jobId, $exception);
        }

        return $job;
    }

    private function addResumeInstructions($jobId, \Throwable $exception)
    {
        return new RuntimeException(
            sprintf(
                '%s Resume or check this schedule job with: bin/magento energetic-collector:generate-schedules %s',
                $exception->getMessage(),
                $jobId
            ),
            0,
            $exception
        );
    }

    private function waitForCompletion($jobId, $pollIntervalSeconds, $maxPolls, $maxUnchangedPolls, $initialJob = null)
    {
        if (!is_int($pollIntervalSeconds) || $pollIntervalSeconds < 0) {
            throw new RuntimeException('Poll interval must be a non-negative integer.');
        }
        if (!is_int($maxPolls) || $maxPolls < 1) {
            throw new RuntimeException('Maximum schedule status polls must be a positive integer.');
        }
        if (!is_int($maxUnchangedPolls) || $maxUnchangedPolls < 1) {
            throw new RuntimeException('Maximum unchanged schedule status polls must be a positive integer.');
        }

        $previousState = null;
        $unchangedPolls = 0;
        for ($attempt = 0; $attempt < $maxPolls; ++$attempt) {
            $job = 0 === $attempt && is_array($initialJob)
                ? $initialJob
                : $this->apiClient->getScheduleJob($jobId);
            $this->requireMatchingJobId($job, $jobId);
            $status = $job['status'] ?? null;
            if ('completed' === $status) {
                return $job;
            }
            if ('failed' === $status) {
                $message = $job['error_message'] ?? 'Schedule generation failed.';
                throw new RuntimeException((string) $message);
            }
            if (!in_array($status, ['awaiting_upload', 'queued', 'running'], true)) {
                throw new RuntimeException('Schedule API returned an unknown job status.');
            }
            $currentState = [
                'status' => $status,
                'updated_at' => $job['updated_at'] ?? null,
            ];
            $canDetectStalledState = in_array($status, ['awaiting_upload', 'queued'], true);
            if ($canDetectStalledState && $currentState === $previousState) {
                ++$unchangedPolls;
                if ($unchangedPolls >= $maxUnchangedPolls) {
                    throw new RuntimeException(
                        sprintf(
                            'Schedule job %s status remained %s without updates across %d polls.',
                            $jobId,
                            $status,
                            $unchangedPolls
                        )
                    );
                }
            } else {
                $previousState = $currentState;
                $unchangedPolls = $canDetectStalledState ? 1 : 0;
            }
            if ($attempt + 1 < $maxPolls && $pollIntervalSeconds > 0) {
                sleep($pollIntervalSeconds);
            }
        }

        throw new RuntimeException(sprintf('Timed out waiting for schedule job %s.', $jobId));
    }

    private function createSamplesArchive($samplesDirectory, $archivePath)
    {
        if (!is_dir($samplesDirectory) || !is_readable($samplesDirectory)) {
            throw new RuntimeException(sprintf('Samples directory is missing or unreadable: %s', $samplesDirectory));
        }

        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('PHP ext-zip is required to create a samples archive.');
        }
        $archive = new \ZipArchive();
        $result = $archive->open($archivePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        if (true !== $result) {
            throw new RuntimeException(sprintf('Could not create samples ZIP archive (code %d).', $result));
        }

        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($samplesDirectory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY
            );
            $sampleFilesAdded = 0;
            $metadataTablesAdded = false;
            foreach ($iterator as $file) {
                $relativePath = substr($file->getPathname(), strlen(rtrim($samplesDirectory, DIRECTORY_SEPARATOR)) + 1);
                $relativePath = str_replace(DIRECTORY_SEPARATOR, '/', $relativePath);
                $isMetadataTables = 'metadata_tables.yaml' === strtolower($file->getFilename());
                if (!$file->isFile() || $file->isLink()) {
                    continue;
                }
                if ($isMetadataTables && 'metadata_tables.yaml' !== $relativePath) {
                    continue;
                }
                if (!$isMetadataTables && !$this->isYamlSample($file->getFilename())) {
                    continue;
                }
                if (false === $archive->addFile($file->getPathname(), $relativePath)) {
                    throw new RuntimeException(sprintf('Could not add sample file to archive: %s', $relativePath));
                }
                if ($isMetadataTables) {
                    $metadataTablesAdded = true;
                } else {
                    ++$sampleFilesAdded;
                }
            }
            if (0 === $sampleFilesAdded || !$metadataTablesAdded) {
                throw new RuntimeException('Samples archive requires YAML samples and a root-level metadata_tables.yaml.');
            }
        } catch (\Throwable $exception) {
            $archive->close();
            if (is_file($archivePath)) {
                unlink($archivePath);
            }
            throw $exception;
        }

        if (!$archive->close()) {
            throw new RuntimeException('Could not finalize samples ZIP archive.');
        }
        if (filesize($archivePath) > self::MAX_ARCHIVE_COMPRESSED_BYTES) {
            unlink($archivePath);
            throw new RuntimeException('Samples archive exceeds 100 MiB.');
        }
    }

    private function isYamlSample($filename)
    {
        return is_string($filename)
            && 1 === preg_match('/\.(yaml|yml)$/i', $filename);
    }

    private function extractSchedules($archivePath, $customSchedulePath)
    {
        if (!is_file($archivePath) || !is_readable($archivePath)) {
            throw new RuntimeException('Schedule result archive was not downloaded.');
        }
        if (filesize($archivePath) > self::MAX_ARCHIVE_COMPRESSED_BYTES) {
            throw new RuntimeException('Schedule result archive exceeds 100 MiB.');
        }

        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('PHP ext-zip is required to extract generated schedules.');
        }
        $archive = new \ZipArchive();
        if (true !== $archive->open($archivePath)) {
            throw new RuntimeException('Schedule result is not a valid ZIP archive.');
        }

        $entries = [];
        $uncompressedBytes = 0;
        $hasYaml = false;
        for ($index = 0; $index < $archive->numFiles; ++$index) {
            $stat = $archive->statIndex($index);
            if (!is_array($stat) || !isset($stat['name'], $stat['size'])) {
                $archive->close();
                throw new RuntimeException('Schedule result archive contains an invalid entry.');
            }
            $name = $stat['name'];
            $isDirectory = substr($name, -1) === '/';
            $relativePath = $isDirectory ? substr($name, 0, -1) : $name;
            $parts = explode('/', $relativePath);
            if ('' === $relativePath
                || false !== strpos($name, '\\')
                || 0 === strpos($name, '/')
                || preg_match('/^[A-Za-z]:/', $name)
                || in_array('..', $parts, true)
                || in_array('.', $parts, true)
                || in_array('', $parts, true)
                || isset($entries[$name])
            ) {
                $archive->close();
                throw new RuntimeException('Unsafe schedule archive entry path.');
            }

            $attributes = 0;
            if ($archive->getExternalAttributesIndex($index, $operatingSystem, $attributes)
                && 3 === $operatingSystem
            ) {
                $unixType = ($attributes >> 16) & 0170000;
                if (in_array($unixType, [0120000, 0010000, 0020000, 0060000, 0140000], true)) {
                    $archive->close();
                    throw new RuntimeException('Unsafe schedule archive entry type.');
                }
            }

            $entries[$name] = true;
            if ($isDirectory) {
                continue;
            }
            if (!preg_match('/\.(yaml|yml)$/i', $relativePath)) {
                $archive->close();
                throw new RuntimeException('Schedule result archive contains a non-YAML file.');
            }
            $uncompressedBytes += (int) $stat['size'];
            if ($uncompressedBytes > self::MAX_ARCHIVE_UNCOMPRESSED_BYTES
                || count($entries) > self::MAX_ARCHIVE_ENTRIES
            ) {
                $archive->close();
                throw new RuntimeException('Schedule result archive exceeds extraction limits.');
            }
            if (preg_match('/\.(yaml|yml)$/i', $relativePath)) {
                $hasYaml = true;
            }
        }

        if (count($entries) > self::MAX_ARCHIVE_ENTRIES || !$hasYaml) {
            $archive->close();
            throw new RuntimeException('Schedule result archive is corrupt, too large, or contains no YAML schedules.');
        }

        $stagingPath = dirname($customSchedulePath) . '/.custom-' . bin2hex(random_bytes(8));
        $backupPath = dirname($customSchedulePath) . '/.custom-backup-' . bin2hex(random_bytes(8));
        $this->ensureDirectory($stagingPath);
        try {
            for ($index = 0; $index < $archive->numFiles; ++$index) {
                $stat = $archive->statIndex($index);
                $name = $stat['name'];
                if (substr($name, -1) === '/') {
                    $this->ensureDirectory($stagingPath . '/' . substr($name, 0, -1));
                    continue;
                }
                $destination = $stagingPath . '/' . $name;
                $this->ensureDirectory(dirname($destination));
                $contents = $archive->getFromIndex($index);
                if (false === $contents || false === file_put_contents($destination, $contents, LOCK_EX)) {
                    throw new RuntimeException(sprintf('Could not extract schedule archive entry: %s', $name));
                }
            }
        } catch (\Throwable $exception) {
            $archive->close();
            $this->removeDirectory($stagingPath);
            throw $exception;
        }
        $archive->close();

        if (is_dir($customSchedulePath)) {
            if (!rename($customSchedulePath, $backupPath)) {
                $this->removeDirectory($stagingPath);
                throw new RuntimeException('Could not preserve the existing custom schedules.');
            }
        }
        if (!rename($stagingPath, $customSchedulePath)) {
            if (is_dir($backupPath)) {
                rename($backupPath, $customSchedulePath);
            }
            $this->removeDirectory($stagingPath);
            throw new RuntimeException('Could not install generated custom schedules.');
        }
        if (is_dir($backupPath)) {
            $this->removeDirectory($backupPath);
        }
    }

    private function ensureDirectory($path)
    {
        if (!is_dir($path) && !mkdir($path, 0775, true) && !is_dir($path)) {
            throw new RuntimeException(sprintf('Could not create directory: %s', $path));
        }
    }

    private function removeDirectory($path)
    {
        if (!is_dir($path) || is_link($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($path);
    }

    private function requireJobId(array $job)
    {
        $jobId = $job['job_id'] ?? null;
        if (!is_string($jobId) || !preg_match('/^[a-f0-9]{32}$/', $jobId)) {
            throw new RuntimeException('Schedule API returned an invalid job ID.');
        }

        return $jobId;
    }

    private function requireMatchingJobId(array $job, $jobId)
    {
        if (($job['job_id'] ?? null) !== $jobId) {
            throw new RuntimeException('Schedule API returned a mismatched job ID.');
        }
    }

    private function validateJobId($jobId)
    {
        if (!is_string($jobId) || !preg_match('/^[a-f0-9]{32}$/', $jobId)) {
            throw new RuntimeException('Schedule job ID must contain exactly 32 lowercase hexadecimal characters.');
        }
    }
}
