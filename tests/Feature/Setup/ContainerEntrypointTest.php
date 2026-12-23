<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Runs the production image's setup script in a scratch directory, with a
 * stand-in artisan that records which cache files are there when it is called.
 */
beforeEach(function () {
    $this->root = sys_get_temp_dir().'/entrypoint-'.Str::random(12);

    File::makeDirectory("{$this->root}/bootstrap/cache", 0755, true);
    File::copy(base_path('version.md'), "{$this->root}/version.md");
    File::put("{$this->root}/artisan", "#!/bin/sh\necho \"\$1:\" bootstrap/cache/* >> calls.log\n");
    File::chmod("{$this->root}/artisan", 0755);
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

test('cached files left empty by a power loss are gone before artisan first runs', function () {
    foreach (['config.php', 'events.php', 'routes-v7.php'] as $file) {
        File::put("{$this->root}/bootstrap/cache/{$file}", '');
    }
    File::put("{$this->root}/bootstrap/cache/packages.php", '<?php return [];');

    $script = File::get(base_path('docker/production/entrypoint.d/00-setup.sh'));
    $process = new Process(['bash', '-c', str_replace('/var/www/html', $this->root, $script)], $this->root, [
        'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
        'DB_CONNECTION' => 'mysql',
        'INVOICESHELF_DOTENV' => 'false',
    ]);
    $process->mustRun();

    $calls = file("{$this->root}/calls.log", FILE_IGNORE_NEW_LINES);

    expect($calls)->toContain('migrate: bootstrap/cache/packages.php')
        ->each->toEndWith(': bootstrap/cache/packages.php');
});
