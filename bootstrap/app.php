<?php
use Illuminate\Foundation\Application;

date_default_timezone_set('UTC');
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(using: static function (): void {
        require dirname(__DIR__).'/routes.php';
    })
    ->withExceptions()
    ->create();
