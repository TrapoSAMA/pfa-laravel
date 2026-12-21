<?php

namespace App\Providers;

use App\Support\Pfa\Config;
use App\Support\PortalNavigation;
use App\Support\PostfixAdmin;
use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        View::composer('postfixadmin.layout', static function (\Illuminate\View\View $view): void {
            $view->with('navigation', PortalNavigation::forRequest(request(), app(PostfixAdmin::class)));
        });

        \Laravel\Sanctum\Sanctum::usePersonalAccessTokenModel(\App\Models\AdminAccessToken::class);
        DB::extend('pfa_api', function (): \Illuminate\Database\Connection {
            if (! function_exists('db_connect')) {
                $this->app->make(PostfixAdmin::class)->boot();
            }

            return (new \App\Support\PostfixAdminDatabase('pfa_api'))->connection();
        });

        DB::extend('pfa_mysql', function (array $config, string $name): MySqlConnection {
            $this->app->make(PostfixAdmin::class)->boot();
            if (! db_mysql()) {
                throw new RuntimeException('The pfa_mysql connection requires a MySQL-compatible Postfix Admin database.');
            }

            $database = Config::read_string('database_name');
            $prefix = Config::read_string('database_prefix');
            $config['name'] = $name;
            $config['database'] = $database;
            $config['prefix'] = $prefix;

            // Open a fresh PDO connection when Laravel connects or reconnects.
            return new MySqlConnection(db_open_connection(...), $database, $prefix, $config);
        });
    }
}
