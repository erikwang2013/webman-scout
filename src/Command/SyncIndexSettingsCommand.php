<?php

/**
 * Copyright (c) erik <erik@erik.xyz> (https://erik.xyz). All Rights Reserved.
 */

namespace Erikwang2013\WebmanScout\Command;

use Exception;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Illuminate\Database\Eloquent\SoftDeletes;
use Erikwang2013\WebmanScout\Concerns\ResolvesScoutModel;
use Erikwang2013\WebmanScout\Contracts\UpdatesIndexSettings;
use Erikwang2013\WebmanScout\EngineManager;
use Illuminate\Container\Container;

#[AsCommand(name: 'scout:sync-index-settings', description: 'Sync your configured index settings with your search engine (Meilisearch)')]
class SyncIndexSettingsCommand extends Command
{
    use ResolvesScoutModel;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected static $defaultName = 'scout:sync-index-settings';

    /**
     * The console command description.
     *
     * @var string
     */
    protected static $defaultDescription = 'Sync your configured index settings with your search engine (Meilisearch)';

    protected function configure(): void
    {
        $this->addOption('driver', '--driver', InputOption::VALUE_REQUIRED, 'The search driver to sync (Defaults to the configured default driver)');
    }

    /**
     * Execute the console command.
     *
     * @param  \Erikwang2013\WebmanScout\EngineManager  $manager
     * @return void
     */
    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $driver =  $input->getOption('driver') ?: scout_config('driver');

        $engine = Container::getInstance()->make(EngineManager::class)->engine($driver);

        if (! $engine instanceof UpdatesIndexSettings) {
            $output->writeln('The "' . $driver . '" engine does not support updating index settings.');
            return Command::FAILURE;
        }

        try {
            $indexes = (array) scout_config($driver.'.index-settings', []);

            if (count($indexes)) {
                foreach ($indexes as $name => $settings) {
                    unset($model);

                    if (! is_array($settings)) {
                        $name = $settings;

                        $settings = [];
                    }

                    if (class_exists($name)) {
                        $model = new $name;
                    }

                    if (
                        isset($model) &&
                        scout_config('soft_delete', false) &&
                        in_array(SoftDeletes::class, class_uses_recursive($model))
                    ) {
                        $settings = $engine->configureSoftDeleteFilter($settings);
                    }

                    $engine->updateIndexSettings($indexName = $this->indexName($name), $settings);

                    $output->writeln('Settings for the [' . $indexName . '] index synced successfully.');
                }
            } else {
                $output->writeln('No index settings found for the "' . $driver . '" engine.');
            }
            return Command::SUCCESS;
        } catch (Exception $exception) {
            $output->writeln($exception->getMessage());
            return Command::FAILURE;
        }
    }

}
