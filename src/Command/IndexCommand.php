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
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Output\OutputInterface;
use Illuminate\Database\Eloquent\SoftDeletes;
use Erikwang2013\WebmanScout\Concerns\ResolvesScoutModel;
use Erikwang2013\WebmanScout\Contracts\UpdatesIndexSettings;
use Erikwang2013\WebmanScout\EngineManager;
use Illuminate\Container\Container;
use Erikwang2013\WebmanScout\Engines\Engine;
use Erikwang2013\WebmanScout\Exceptions\NotSupportedException;


#[AsCommand(name: 'scout:index', description: 'Create an index')]
class IndexCommand extends Command
{
    use ResolvesScoutModel;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected static $defaultName = 'scout:index';

    /**
     * The console command description.
     *
     * @var string
     */
    protected static $defaultDescription = 'Create an index';


    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::REQUIRED, 'The name of the index');
        $this->addOption('key', '--key', InputOption::VALUE_REQUIRED, 'The name of the primary key');
    }
    /**
     * Execute the console command.
     *
     * @param  \Erikwang2013\WebmanScout\EngineManager  $manager
     * @return void
     */
    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $engine = Container::getInstance()->make(EngineManager::class)->engine();
        try {
            $options = [];

            if ($input->getOption('key')) {
                $options = ['primaryKey' => $input->getOption('key')];
            }

            if (class_exists($modelName = $input->getArgument('name'))) {
                $reflection = new \ReflectionClass($modelName);
                $model = $reflection->isInstantiable() ? $reflection->newInstance() : null;
            }

            $name = $this->indexName($input->getArgument('name'));

            $this->createIndex($engine, $name, $options);

            if ($engine instanceof UpdatesIndexSettings) {
                $driver = scout_config('driver');

                $class = isset($model) ? get_class($model) : null;

                $settings = scout_config($driver.'.index-settings.'.$name)
                    ?? scout_config($driver.'.index-settings.'.$class)
                    ?? [];

                if (
                    isset($model) &&
                    scout_config('soft_delete', false) &&
                    in_array(SoftDeletes::class, class_uses_recursive($model))
                ) {
                    $settings = $engine->configureSoftDeleteFilter($settings);
                }

                if ($settings) {
                    $engine->updateIndexSettings($name, $settings);
                }
            }

           $output->writeln('Index ["'.$name.'"] created successfully.');
            return Command::SUCCESS;
        } catch (Exception $exception) {
            $output->writeln($exception->getMessage());
           return Command::FAILURE;
        }
    }

    /**
     * Create a search index.
     *
     * @param  \Erikwang2013\WebmanScout\Engines\Engine  $engine
     * @param  string  $name
     * @param  array  $options
     * @return void
     */
    protected function createIndex(Engine $engine, $name, $options): void
    {
        try {
            $engine->createIndex($name, $options);
        } catch (NotSupportedException) {
            return;
        }
    }

}
