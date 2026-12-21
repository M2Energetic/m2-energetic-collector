<?php

declare(strict_types=1);

namespace Energetic\M2EnergeticCollector\Service;

interface ScheduleGenerationApiClient
{
    /**
     * @param string $idempotencyKey
     *
     * @return array
     */
    public function createScheduleJob($idempotencyKey);

    /**
     * @param string $uploadUrl
     * @param array $uploadFieldsOrHeaders
     * @param string $archivePath
     * @param string $uploadMethod
     *
     * @return void
     */
    public function uploadSamplesArchive($uploadUrl, array $uploadFieldsOrHeaders, $archivePath, $uploadMethod = 'POST');

    /**
     * @param string $jobId
     *
     * @return array
     */
    public function completeScheduleJob($jobId);

    /**
     * @param string $jobId
     *
     * @return array
     */
    public function getScheduleJob($jobId);

    /**
     * @param string $jobId
     *
     * @return array
     */
    public function getScheduleResult($jobId);

    /**
     * @param string $downloadUrl
     * @param string $destinationPath
     *
     * @return void
     */
    public function downloadScheduleResult($downloadUrl, $destinationPath);
}
