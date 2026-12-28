<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

it('does not ship a root package version that would stale path create-project locks', function (): void {
    $composer = json_decode(
        File::get(base_path('composer.json')),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );

    expect($composer)->not->toHaveKey('version');
});

it('runs Pest through the git-aware runner', function (): void {
    $composer = json_decode(
        File::get(base_path('composer.json')),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );

    expect($composer['scripts']['test'])->toBe('@php scripts/run-pest.php')
        ->and($composer['scripts']['test:browser'])->toBe('@php scripts/run-browser-tests.php')
        ->and($composer['scripts']['dev'][1] ?? '')->toContain('bunx concurrently')
        ->and($composer['scripts']['dev'][1] ?? '')->toContain('bun run dev')
        ->and($composer['scripts']['dev'][1] ?? '')->not->toContain('npx ')
        ->and($composer['scripts']['dev'][1] ?? '')->not->toContain('npm run dev');
});

it('lets composer scripts run longer than the default process timeout', function (): void {
    $composer = json_decode(
        File::get(base_path('composer.json')),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );

    // The full suite takes longer than Composer's default 300-second limit.
    expect($composer['config']['process-timeout'] ?? null)->toBe(0);
});

it('ships a committed git hook that installs itself', function (): void {
    // `vp config` (run by `bun install` via the prepare script) points
    // core.hooksPath at VitePlus's dispatcher, which sources this file. It
    // must be committed and executable or the dispatcher silently exits 0 and
    // the hook does not run.
    $path = base_path('.vite-hooks/pre-commit');

    expect(File::exists($path))->toBeTrue('.vite-hooks/pre-commit must be committed')
        ->and(is_executable($path))->toBeTrue('.vite-hooks/pre-commit must be executable')
        ->and(File::get($path))->toContain('vp staged');
});

it('forwards composer test arguments to pest instead of artisan', function (): void {
    $filter = new Process(
        ['composer', 'test', '--', '--filter=it asserts true is true', '--compact'],
        base_path(),
    );
    $filter->setTimeout(60);
    $filter->mustRun();

    $filterOutput = $filter->getOutput().$filter->getErrorOutput();

    expect($filterOutput)
        ->toContain('Tests:')
        ->toContain('1 passed')
        ->not->toContain('The "--filter" option does not exist');

    $path = new Process(
        ['composer', 'test', '--', 'tests/Unit/ExampleTest.php', '--compact'],
        base_path(),
    );
    $path->setTimeout(60);
    $path->mustRun();

    $pathOutput = $path->getOutput().$path->getErrorOutput();

    expect($pathOutput)
        ->toContain('Tests:')
        ->toContain('1 passed')
        ->not->toContain('The "--filter" option does not exist');
});

it('does not reintroduce git config hooks, which cannot ship configured', function (): void {
    // hook.<name>.event needs Git 2.54+ and lives in per-clone git config, so it
    // can never be committed -- that is why it required eight manual commands.
    // setup.php also used to unset core.hooksPath, disabling the dispatcher.
    foreach (['README.md', 'setup.php', 'resources/markdown/create.md'] as $file) {
        expect(File::get(base_path($file)))
            ->not->toContain('hook.launch-')
            ->not->toContain('--unset core.hooksPath');
    }
});

it('keeps the composer manifest installable from a public registry', function (): void {
    $composer = json_decode(
        File::get(base_path('composer.json')),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );

    // Path repositories and @dev constraints resolve only on the maintainer's machine and
    // would break `composer create-project` for anyone downloading the kit. Local packages
    // are linked with `composer link` instead.
    expect($composer)->not->toHaveKey('repositories');

    $constraints = array_merge($composer['require'] ?? [], $composer['require-dev'] ?? []);

    foreach ($constraints as $package => $constraint) {
        expect($constraint)->not->toContain('@dev', "{$package} must not use a @dev constraint");
    }
});

it('requires the PHP, Laravel and Launch Laravel versions that Keyring needs', function (): void {
    $composer = json_decode(
        File::get(base_path('composer.json')),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );

    // launch-laravel 0.4 requires the other two, so these move together.
    expect($composer['require'])
        ->toMatchArray([
            'php' => '^8.5',
            'laravel/framework' => '^13.46',
            'nckrtl/launch-laravel' => '^0.4',
        ]);
});

it('locks the published Launch Laravel package', function (): void {
    $lock = json_decode(
        File::get(base_path('composer.lock')),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );

    $package = collect($lock['packages'])->firstWhere('name', 'nckrtl/launch-laravel');

    // Packagist adds the notification URL. A path or VCS repository leaves it out.
    expect($package['version'])->toStartWith('v0.4.')
        ->and($package['dist']['type'])->toBe('zip')
        ->and($package['notification-url'] ?? null)->toBe('https://packagist.org/downloads/');
});

it('leaves Keyring to the Launch Laravel setups', function (): void {
    $composer = json_decode(
        File::get(base_path('composer.json')),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );
    $package = json_decode(
        File::get(base_path('package.json')),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );

    // `launch:setup` installs both packages. The kit itself ships without authentication.
    $names = array_keys(array_merge(
        $composer['require'] ?? [],
        $composer['require-dev'] ?? [],
        $package['dependencies'] ?? [],
        $package['devDependencies'] ?? [],
    ));

    expect(array_filter($names, fn (string $name): bool => str_contains($name, 'keyring')))->toBe([]);
})->skip(
    // This file ships with every new app, where `launch:setup` publishes the config.
    fn (): bool => File::exists(config_path('keyring.php')),
    'Keyring is installed in this application.',
);
