<?php
namespace Safepay;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Safepay\Console\SyncPayoutsCommand;
use Safepay\Services\EscrowService;
use Safepay\Services\FedapayService;

class SafePayServiceProvider extends ServiceProvider{
    public function register():void{
        $this->app->singleton(EscrowService::class, function ($app){
            return new EscrowService($app->make(FedapayService::class));
        });

        $this->mergeConfigFrom(__DIR__.'/../config/safepay.php', 'safepay');
    }

    public function boot():void{
        $this->publishes([
            __DIR__.'/../config/safepay.php' => config_path('safepay.php')
        ], 'safepay-config');

        $this->publishes([
            __DIR__.'/../database/migrations' => database_path('migrations')
        ], 'safepay-migrations');

        // Évite la double exécution si l'utilisateur a publié les migrations. Vérifié fichier par fichier,
        // pour que les migrations ajoutées par une mise à jour soient chargées même si les anciennes sont publiées.
        foreach (glob(__DIR__.'/../database/migrations/*.php') as $migration) {
            $name = substr(basename($migration), strlen('0000_00_00_000000'));

            if (empty(glob(database_path('migrations/*'.$name)))) {
                $this->loadMigrationsFrom($migration);
            }
        }
        $this->loadRoutesFrom(__DIR__.'/../routes/safepay.php');

        if ($this->app->runningInConsole()) {
            $this->commands([SyncPayoutsCommand::class]);
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command(SyncPayoutsCommand::class)->everyFiveMinutes();
            });
        }
    }
}