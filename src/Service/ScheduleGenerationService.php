<?php

declare(strict_types=1);

namespace Energetic\M2EnergeticCollector\Service;

use Magento\Framework\App\Filesystem\DirectoryList;
use Energetic\M2Energetic\Provider\ConfigProvider;
use RuntimeException;


class ScheduleGenerationService
{
    private const SAMPLE_DIRECTORY = 'energetic/samples';
    private const CUSTOM_SCHEDULE_DIRECTORY = 'energetic/schedules/custom';
    private const MAX_STATUS_WAIT_SECONDS = 21600;
    private const QUEUED_POLL_INTERVAL_START_SECONDS = 3;
    private const QUEUED_POLL_INTERVAL_MAX_SECONDS = 15;
    private const RUNNING_POLL_INTERVAL_SECONDS = 2;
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
        ?callable $progressCallback = null,
        ?callable $chargeConfirmationCallback = null
    )
    {
        if (null === $this->configProvider->getApiKey()) {
            throw new RuntimeException('Missing energetic/api_key in env.php.');
        }
        $varPath = $this->directoryList->getPath(DirectoryList::VAR_DIR);
        $customSchedulePath = $varPath . '/' . self::CUSTOM_SCHEDULE_DIRECTORY;
        $temporaryBaseDirectory = $varPath . '/energetic/schedule-generation';
        $temporaryDirectoryData = $this->createTemporaryDirectory($temporaryBaseDirectory, $varPath . '/energetic');
        $temporaryDirectory = $temporaryDirectoryData['path'];
        $temporaryDirectoryLock = $temporaryDirectoryData['lock'];
        try {
            return $this->generateInTemporaryDirectory(
                $jobId,
                $progressCallback,
                $chargeConfirmationCallback,
                $varPath,
                $customSchedulePath,
                $temporaryDirectory
            );
        } finally {
            $parentLock = null;
            try {
                $parentLock = $this->openDirectoryLock($varPath . '/energetic/.schedule-generation.lock');
                flock($temporaryDirectoryLock, LOCK_UN);
                fclose($temporaryDirectoryLock);
                $temporaryDirectoryLock = null;
                $this->removeDirectory($temporaryDirectory);
                $this->removeEmptyTemporaryDirectoriesLocked($temporaryBaseDirectory);
            } finally {
                if (is_resource($parentLock)) {
                    flock($parentLock, LOCK_UN);
                    fclose($parentLock);
                }
                if (is_resource($temporaryDirectoryLock)) {
                    flock($temporaryDirectoryLock, LOCK_UN);
                    fclose($temporaryDirectoryLock);
                }
            }
        }
    }

    private function generateInTemporaryDirectory(
        $jobId,
        ?callable $progressCallback,
        ?callable $chargeConfirmationCallback,
        $varPath,
        $customSchedulePath,
        $temporaryDirectory
    ) {
        $initialJob = null;

        if (null === $jobId || '' === $jobId) {
            $archivePath = $temporaryDirectory . '/samples-' . bin2hex(random_bytes(8)) . '.zip';
            try {
                $this->notifyProgress($progressCallback, $jobId, 'compressing_samples');
                $this->createSamplesArchive($varPath . '/' . self::SAMPLE_DIRECTORY, $archivePath);
                $this->notifyProgress($progressCallback, $jobId, 'creating_schedule_job');
                $job = $this->apiClient->createScheduleJob(bin2hex(random_bytes(16)));
                $jobId = $this->requireJobId($job);
                $this->notifyProgress($progressCallback, $jobId, 'schedule_job_created', $job);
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
                        $this->notifyProgress($progressCallback, $jobId, 'uploading_samples');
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
                if ('awaiting_upload' === ($initialJob['status'] ?? null)
                    && empty($initialJob['charged'])
                ) {
                    if (null === $chargeConfirmationCallback
                        || !$chargeConfirmationCallback()
                    ) {
                        throw new RuntimeException('Charge was not approved; the job was not submitted.');
                    }
                    $initialJob = $this->apiClient->completeScheduleJob($jobId);
                    $this->requireMatchingJobId($initialJob, $jobId);
                } elseif ('queued' === ($initialJob['status'] ?? null)) {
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
                $progressCallback,
                $initialJob
            );
            $this->notifyProgress($progressCallback, $jobId, 'downloading_result', $job);
            $result = $this->apiClient->getScheduleResult($jobId);
            $downloadUrl = $result['download_url'] ?? null;
            if (!is_string($downloadUrl) || '' === $downloadUrl) {
                throw new RuntimeException('Schedule API returned an invalid result download URL.');
            }

            $resultArchivePath = $temporaryDirectory . '/schedules-' . $jobId . '-' . bin2hex(random_bytes(6)) . '.zip';
            try {
                $this->apiClient->downloadScheduleResult($downloadUrl, $resultArchivePath);
                $this->notifyProgress($progressCallback, $jobId, 'installing_schedules', $job);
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

    private function waitForCompletion($jobId, ?callable $progressCallback = null, $initialJob = null)
    {
        $deadline = microtime(true) + self::MAX_STATUS_WAIT_SECONDS;
        $queuedPollInterval = self::QUEUED_POLL_INTERVAL_START_SECONDS;
        $job = $initialJob;
        while (true) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException(
                    sprintf(
                        'Stopped waiting after %d hours for schedule job %s. The job was not cancelled.',
                        (int) (self::MAX_STATUS_WAIT_SECONDS / 3600),
                        $jobId
                    )
                );
            }

            if (!is_array($job)) {
                $job = $this->apiClient->getScheduleJob($jobId);
            }
            $this->requireMatchingJobId($job, $jobId);
            $status = $job['status'] ?? null;
            if ('completed' === $status) {
                $this->notifyProgress($progressCallback, $jobId, 'worker_complete', $job);
                return $job;
            }
            if ('failed' === $status) {
                $message = $job['error_message'] ?? 'Schedule generation failed.';
                throw new RuntimeException((string) $message);
            }
            if (!in_array($status, ['awaiting_upload', 'queued', 'running'], true)) {
                throw new RuntimeException('Schedule API returned an unknown job status.');
            }

            $remoteProgress = $job['progress'] ?? null;
            $phase = is_array($remoteProgress) && !empty($remoteProgress['phase'])
                ? $remoteProgress['phase']
                : ('running' === $status ? 'starting_worker' : $status);
            $this->notifyProgress($progressCallback, $jobId, $phase, $job);
            $job = null;

            if (in_array($status, ['awaiting_upload', 'queued'], true)) {
                usleep($queuedPollInterval * 1000000);
                $queuedPollInterval = min(
                    self::QUEUED_POLL_INTERVAL_MAX_SECONDS,
                    $queuedPollInterval * 2
                );
            } else {
                usleep(self::RUNNING_POLL_INTERVAL_SECONDS * 1000000);
                $queuedPollInterval = self::QUEUED_POLL_INTERVAL_START_SECONDS;
            }
        }
    }

    private function notifyProgress(?callable $progressCallback, $jobId, $phase, ?array $job = null)
    {
        if (null === $progressCallback) {
            return;
        }

        $progress = is_array($job['progress'] ?? null) ? $job['progress'] : [];
        $progressCallback([
            'job_id' => $jobId,
            'status' => $job['status'] ?? null,
            'phase' => 'completed' === ($job['status'] ?? null)
                ? 'worker_complete'
                : ('schedule_job_created' === $phase ? $phase : ($progress['phase'] ?? $phase)),
            'completed' => $progress['completed'] ?? null,
            'total' => $progress['total'] ?? null,
            'last_completed_item' => $progress['last_completed_item'] ?? null,
            'updated_at' => $progress['updated_at'] ?? null,
        ]);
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

    private function createTemporaryDirectory($basePath, $parentPath)
    {
        $this->ensureDirectory($parentPath);
        $parentLock = $this->openDirectoryLock($parentPath . '/.schedule-generation.lock');
        try {
            $this->ensureDirectory($basePath);
            do {
                $temporaryDirectory = $basePath . '/' . bin2hex(random_bytes(8));
                if (mkdir($temporaryDirectory, 0775)) {
                    $lockPath = $temporaryDirectory . '/.lock';
                    $lock = fopen($lockPath, 'c');
                    if (false !== $lock && flock($lock, LOCK_EX | LOCK_NB)) {
                        return [
                            'path' => $temporaryDirectory,
                            'lock' => $lock,
                        ];
                    }
                    if (is_resource($lock)) {
                        fclose($lock);
                    }
                    $this->removeDirectory($temporaryDirectory);
                    throw new RuntimeException(sprintf('Could not lock directory: %s', $temporaryDirectory));
                }
            } while (is_dir($temporaryDirectory));

            throw new RuntimeException(sprintf('Could not create directory: %s', $temporaryDirectory));
        } finally {
            flock($parentLock, LOCK_UN);
            fclose($parentLock);
        }
    }

    private function openDirectoryLock($path)
    {
        $lock = fopen($path, 'c');
        if (false === $lock || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException(sprintf('Could not lock directory: %s', dirname($path)));
        }

        return $lock;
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

    private function removeEmptyTemporaryDirectoriesLocked($path)
    {
        if (!is_dir($path) || is_link($path)) {
            return;
        }

        foreach (new \DirectoryIterator($path) as $entry) {
            if ($entry->isDot() || !$entry->isDir() || $entry->isLink()) {
                continue;
            }

            $directory = $entry->getPathname();
            $lockPath = $directory . '/.lock';
            $hadLockFile = is_file($lockPath);
            $lock = @fopen($lockPath, 'c');
            if (false === $lock) {
                continue;
            }
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                fclose($lock);
                continue;
            }

            try {
                if ($this->containsTemporaryFiles($directory, $lockPath)) {
                    if (!$hadLockFile) {
                        @unlink($lockPath);
                    }
                    continue;
                }
                $this->removeEmptyDirectoriesRecursively($directory);
                @unlink($lockPath);
                @rmdir($directory);
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        @rmdir($path);
    }

    private function containsTemporaryFiles($path, $lockPath)
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $entry) {
            if ($entry->isLink() || (!$entry->isDir() && $entry->getPathname() !== $lockPath)) {
                return true;
            }
        }

        return false;
    }

    private function removeEmptyDirectoriesRecursively($path)
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            if (!$entry->isDir() || $entry->isLink()) {
                continue;
            }
            @rmdir($entry->getPathname());
        }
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
