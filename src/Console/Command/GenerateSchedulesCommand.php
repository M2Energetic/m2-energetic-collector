<?php

declare(strict_types=1);

namespace PCODE\M2EnergeticCollector\Console\Command;

use Magento\Framework\App\Filesystem\DirectoryList;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2EnergeticCollector\Service\ScheduleGenerationService;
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
    private const OPTION_POLL_INTERVAL = 'poll-interval';
    private const OPTION_MAX_POLLS = 'max-polls';
    private const OPTION_MAX_UNCHANGED_POLLS = 'max-unchanged-polls';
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
            self::OPTION_POLL_INTERVAL,
            null,
            InputOption::VALUE_REQUIRED,
            'Seconds between job status checks',
            10
        );
        $this->addOption(
            self::OPTION_MAX_POLLS,
            null,
            InputOption::VALUE_REQUIRED,
            'Maximum number of job status checks',
            360
        );
        $this->addOption(
            self::OPTION_MAX_UNCHANGED_POLLS,
            null,
            InputOption::VALUE_REQUIRED,
            'Stop if an awaiting_upload or queued job remains unchanged for this many status checks',
            3
        );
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

        $pollInterval = $this->parseNonNegativeInteger($input->getOption(self::OPTION_POLL_INTERVAL));
        $maxPolls = $this->parsePositiveInteger($input->getOption(self::OPTION_MAX_POLLS));
        $maxUnchangedPolls = $this->parsePositiveInteger($input->getOption(self::OPTION_MAX_UNCHANGED_POLLS));
        if (null === $pollInterval || null === $maxPolls || null === $maxUnchangedPolls) {
            $output->writeln('<error>Poll interval must be non-negative; max polls and max unchanged polls must be positive integers.</error>');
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

        try {
            $result = $this->scheduleGenerationService->generate(
                $jobId,
                $pollInterval,
                $maxPolls,
                $maxUnchangedPolls
            );
        } catch (Throwable $exception) {
            if (null !== $exception->getPrevious()) {
                $output->writeln('<error>Schedule generation failed. ' . $exception->getMessage() . '</error>');
                return 1;
            }
            $output->writeln('<error>' . $exception->getMessage() . '</error>');
            return 1;
        }

        $output->writeln('<info>Schedule job ' . $result['job_id'] . ' completed. Schedules installed in var/energetic/schedules/custom.</info>');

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
            'This request will charge $10.00 if accepted. Continue? [y/N] ',
            false
        );

        return $this->getHelper('question')->ask($input, $output, $question);
    }

    private function parseNonNegativeInteger($value)
    {
        $value = (string) $value;
        if (!preg_match('/^(0|[1-9][0-9]*)$/', $value)) {
            return null;
        }

        return (int) $value;
    }

    private function parsePositiveInteger($value)
    {
        $parsed = $this->parseNonNegativeInteger($value);

        return null !== $parsed && $parsed > 0 ? $parsed : null;
    }
}
