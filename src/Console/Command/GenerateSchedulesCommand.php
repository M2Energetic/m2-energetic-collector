<?php

declare(strict_types=1);

namespace Energetic\M2EnergeticCollector\Console\Command;

use Magento\Framework\App\Filesystem\DirectoryList;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2EnergeticCollector\Service\ScheduleGenerationService;
use Throwable;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

class GenerateSchedulesCommand extends Command
{
    private const COMMAND_NAME = 'energetic-collector:generate-schedules';
    private const ARGUMENT_JOB_ID = 'job_id';
    private const OPTION_YES = 'yes';

    /**
     * @var DirectoryList
     */
    private $directoryList;

    /**
     * @var ConfigProvider
     */
    private $configProvider;

    /**
     * @var ScheduleGenerationService
     */
    private $scheduleGenerationService;

    public function __construct(
        DirectoryList $directoryList,
        ConfigProvider $configProvider,
        ScheduleGenerationService $scheduleGenerationService,
        ?string $name = null
    ) {
        parent::__construct($name);
        $this->directoryList = $directoryList;
        $this->configProvider = $configProvider;
        $this->scheduleGenerationService = $scheduleGenerationService;
    }

    protected function configure()
    {
        $this->setName(self::COMMAND_NAME)
            ->setDescription('Send collected samples to Energetic and install generated schedules');

        $this->addArgument(self::ARGUMENT_JOB_ID, InputArgument::OPTIONAL, 'Resume an existing schedule job');
        $this->addOption(
            self::OPTION_YES,
            'y',
            InputOption::VALUE_NONE,
            'Confirm the $10 schedule-generation charge'
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $jobId = $input->getArgument(self::ARGUMENT_JOB_ID);
        if (null === $this->configProvider->getApiKey()) {
            $output->writeln('<error>Set energetic/api_key in app/etc/env.php before generating schedules.</error>');
            return 1;
        }

        $samplesDirectory = $this->directoryList->getPath(DirectoryList::VAR_DIR) . '/energetic/samples';
        if ((null === $jobId || '' === $jobId)
            && (!is_dir($samplesDirectory)
                || !$this->containsFiles($samplesDirectory)
            )
        ) {
            $output->writeln('<error>No samples found in var/energetic/samples.</error>');
            return 1;
        }

        if ((null === $jobId || '' === $jobId)
            && !$input->getOption(self::OPTION_YES)
            && !$this->confirmCharge($input, $output)
        ) {
            $output->writeln('<comment>Schedule generation cancelled; no job was submitted.</comment>');
            return 1;
        }

        $progressBar = null;
        try {
            $progressBar = $this->createProgressBar($output);
            $sampleProgressStartedAt = null;
            $conceptProgressStartedAt = null;
            $lastPrintedProgress = null;
            $reportProgress = function (array $progress) use (
                $output,
                $progressBar,
                &$sampleProgressStartedAt,
                &$conceptProgressStartedAt,
                &$lastPrintedProgress
            ) {
                $phase = (string) ($progress['phase'] ?? 'working');
                $completed = $progress['completed'] ?? null;
                $total = $progress['total'] ?? null;
                $lastCompletedItem = $progress['last_completed_item'] ?? null;
                $progressJobId = $progress['job_id'] ?? null;
                if ('schedule_job_created' === $phase
                    && is_string($progressJobId)
                    && '' !== $progressJobId
                ) {
                    if (null !== $progressBar && $output->isDecorated()) {
                        $progressBar->clear();
                    }
                    $output->writeln('Schedule job created: ' . $progressJobId);
                    $output->writeln(
                        'Resume with: bin/magento ' . self::COMMAND_NAME . ' ' . $progressJobId
                    );
                }
                $message = $this->progressMessage($phase, $completed, $total, $lastCompletedItem);

                if (is_int($completed) && is_int($total) && $total > 0) {
                    if ('generating_concepts' === $phase) {
                        $sampleProgressStartedAt = null;
                        if ($completed > 0 && null === $conceptProgressStartedAt) {
                            $conceptProgressStartedAt = ['at' => microtime(true), 'completed' => $completed];
                        }
                        if (
                            $completed >= 4
                            && $completed < $total
                            && !(is_string($lastCompletedItem)
                                && 0 === strpos($lastCompletedItem, 'Generated concept request')
                            )
                            && null !== $conceptProgressStartedAt
                            && $completed - $conceptProgressStartedAt['completed'] >= 3
                        ) {
                            $elapsed = microtime(true) - $conceptProgressStartedAt['at'];
                            $units = $completed - $conceptProgressStartedAt['completed'];
                            $etaSeconds = (int) round($elapsed / $units * ($total - $completed));
                            $message .= sprintf(' (ETA %s)', $this->formatDuration($etaSeconds));
                            $conceptProgressStartedAt = ['at' => microtime(true), 'completed' => $completed];
                        }
                    } elseif ('processing_samples' === $phase) {
                        $conceptProgressStartedAt = null;
                        $sampleProgressStartedAt = null;
                    } elseif ($completed > 0 && null === $sampleProgressStartedAt) {
                        $sampleProgressStartedAt = microtime(true);
                    }
                    if (null !== $progressBar) {
                        $progressBar->setMaxSteps($total);
                        $progressBar->setProgress(min($completed, $total));
                    }

                    if (
                        'processing_samples' === $phase
                        && $completed >= 2
                        && $completed < $total
                        && null !== $sampleProgressStartedAt
                    ) {
                        $etaSeconds = (int) round(
                            (microtime(true) - $sampleProgressStartedAt)
                            / ($completed - 1)
                            * ($total - $completed)
                        );
                        $message .= sprintf(' (ETA %s)', $this->formatDuration($etaSeconds));
                    }
                    if (null !== $progressBar) {
                        $progressBar->setFormat('%message% [%bar%] %current%/%max%');
                    }
                } else {
                    if (null !== $progressBar) {
                        $progressBar->setFormat('%message%');
                    }
                    $sampleProgressStartedAt = null;
                    $conceptProgressStartedAt = null;
                }
                if (null !== $progressBar) {
                    $progressBar->setMessage($message);
                }

                if (null !== $progressBar && $output->isDecorated()) {
                    $progressBar->display();
                    return;
                }

                $fingerprint = [$phase, $completed, $total, $lastCompletedItem];
                if ($fingerprint !== $lastPrintedProgress) {
                    $output->writeln($message);
                    $lastPrintedProgress = $fingerprint;
                }
            };
            $result = $this->scheduleGenerationService->generate(
                $jobId,
                $reportProgress,
                function () use ($input, $output) {
                    if ($input->getOption(self::OPTION_YES)) {
                        return true;
                    }

                    return $this->confirmCharge($input, $output);
                }
            );
            if (null !== $progressBar) {
                $progressBar->setFormat('%message%');
                $progressBar->setMessage('Schedule generation complete');
                $progressBar->finish();
            }
            if (null !== $progressBar && $output->isDecorated()) {
                $output->writeln('');
            }
        } catch (Throwable $exception) {
            if (null !== $progressBar && $output->isDecorated()) {
                $progressBar->clear();
                $output->writeln('');
            }
            if (null !== $exception->getPrevious()) {
                $output->writeln('<error>Schedule generation failed. ' . $exception->getMessage() . '</error>');
                return 1;
            }
            $output->writeln('<error>' . $exception->getMessage() . '</error>');
            return 1;
        }

        $output->writeln('<info>Schedule job ' . $result['job_id'] . ' completed. Schedules installed in var/energetic/schedules/custom.</info>');
        $output->writeln("<info>To use generated custom schedule set energetic => schedule_type => 'custom' in env.php</info>");

        return 0;
    }

    private function containsFiles($directory)
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && !$file->isLink()) {
                return true;
            }
        }

        return false;
    }

    private function confirmCharge(InputInterface $input, OutputInterface $output)
    {
        $question = new ConfirmationQuestion(
            'Get credits at https://energetic.scors.net '
            . 'This request will charge $10.00 if accepted. Continue? [y/N] ',
            false
        );

        return $this->getHelper('question')->ask($input, $output, $question);
    }

    private function progressMessage($phase, $completed, $total, $lastCompletedItem)
    {
        $messages = [
            'compressing_samples' => 'Compressing samples',
            'creating_schedule_job' => 'Creating schedule job',
            'schedule_job_created' => 'Schedule job created',
            'uploading_samples' => 'Uploading samples',
            'awaiting_upload' => 'Waiting for sample upload',
            'queued' => 'Waiting for a worker',
            'running' => 'Worker started',
            'worker_complete' => 'Worker complete',
            'starting_worker' => 'Worker started; waiting for progress',
            'preparing_input' => 'Preparing input',
            'pre_generating_concepts' => 'Pre-generating concepts',
            'generating_concepts' => 'Generating concepts',
            'processing_samples' => 'Processing samples',
            'packaging_result' => 'Packaging result',
            'uploading_result' => 'Uploading result',
            'downloading_result' => 'Downloading schedules',
            'installing_schedules' => 'Installing schedules',
        ];
        $message = $messages[$phase] ?? ucfirst(str_replace('_', ' ', $phase));
        if ('pre_generating_concepts' === $phase && is_int($completed) && is_int($total) && $total > 0) {
            $message .= sprintf(
                ' (%d/%d)',
                min($completed, $total),
                $total
            );
        } elseif (is_int($completed) && is_int($total) && $total > 0) {
            $message .= sprintf(
                ' (%d/%d)',
                min($completed, $total),
                $total
            );
        }

        if (is_string($lastCompletedItem) && '' !== $lastCompletedItem) {
            $safeLabel = str_replace(['<', '>'], ['‹', '›'], $lastCompletedItem);
            $safeLabel = preg_replace('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', '', $safeLabel);
            $message .= ' — ' . ('pre_generating_concepts' === $phase ? $safeLabel : 'last: ' . basename($safeLabel));
        }

        return $message;
    }

    private function createProgressBar(OutputInterface $output)
    {
        $className = 'Symfony\\Component\\Console\\Helper\\ProgressBar';
        if (!class_exists($className)) {
            return null;
        }

        $progressBarReflection = new \ReflectionClass($className);
        foreach (['clear', 'setMaxSteps', 'setProgress'] as $methodName) {
            if (!$progressBarReflection->hasMethod($methodName)
                || !$progressBarReflection->getMethod($methodName)->isPublic()
            ) {
                return null;
            }
        }

        $progressBar = new $className($output);
        $progressBar->setFormat('%message%');
        $progressBar->start();

        return $progressBar;
    }

    private function formatDuration($seconds)
    {
        $hours = (int) floor($seconds / 3600);
        $minutes = (int) floor(($seconds % 3600) / 60);
        $remainingSeconds = $seconds % 60;

        if ($hours > 0) {
            return sprintf('%dh %dm', $hours, $minutes);
        }

        return sprintf('%dm %02ds', $minutes, $remainingSeconds);
    }
}
