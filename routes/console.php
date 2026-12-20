<?php

use App\Actions\Notifications\SendDueDigests;
use App\Jobs\SendAccountDigest;
use App\Jobs\VectorizeKnowledgePage;
use App\Models\KnowledgePage;
use App\Models\User;
use App\Support\AppIconFactory;
use App\Support\WebpConverter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('knowledge:reembed {--workspace= : ULID of a single workspace to re-vectorize (defaults to every workspace)}', function (): void {
    $workspaceId = $this->option('workspace');

    KnowledgePage::withoutWorkspaceScope()
        ->when($workspaceId !== null, fn ($query) => $query->where('workspace_id', $workspaceId))
        ->orderBy('id')
        ->each(fn (KnowledgePage $page) => VectorizeKnowledgePage::dispatch($page));

    if ($workspaceId !== null) {
        $this->info("Re-vectorization queued for workspace {$workspaceId}.");
    }
})->purpose('Re-run embedding vectorization for every knowledge page, or one workspace with --workspace (use after changing the embeddings model or dimensions)');

Artisan::command('images:webp {input : Path to the source JPG or PNG} {--sizes=1536,1024,768,480 : Comma-separated target widths} {--quality=82 : WebP quality, 0-100} {--output-dir= : Directory for the generated files, default is next to the input} {--icon : Generate the site icon set instead of the size variants}', function (): int {
    $input = (string) $this->argument('input');
    $outputDir = $this->option('output-dir');
    $converter = new WebpConverter((int) $this->option('quality'));

    try {
        if ($this->option('icon')) {
            $target = $outputDir ?? public_path();
            $files = $converter->generateIcons($input, $target);
            $this->info('Site icons generated in '.$target.':');
        } else {
            $sizes = array_values(array_filter(array_map('intval', explode(',', (string) $this->option('sizes')))));
            $target = $outputDir ?? pathinfo(realpath($input) ?: $input, PATHINFO_DIRNAME);
            $files = $converter->convert($input, $target, $sizes);
            $this->info('WebP files generated in '.$target.':');
        }
    } catch (InvalidArgumentException $exception) {
        $this->error($exception->getMessage());

        return 1;
    }

    foreach ($files as $file) {
        $this->line('  '.$file);
    }

    return 0;
})->purpose('Convert a JPG/PNG to optimized webp size variants, or generate the site icon set with --icon');

Artisan::command('images:app-icons {--output-dir= : Directory for the generated icons, default is the public directory}', function (): int {
    $target = $this->option('output-dir') ?? public_path();
    $files = (new AppIconFactory)->writeIcons($target);

    $this->info('App icons generated in '.$target.':');

    foreach ($files as $file) {
        $this->line('  '.$file);
    }

    return 0;
})->purpose('Draw the PWA icon set (apple-touch + android-chrome, maskable variant) in pure GD from the brand SVG geometry');

Artisan::command('notifications:send-digests', function (): void {
    $userIds = SendDueDigests::run(CarbonImmutable::now());

    User::query()
        ->whereIn('id', $userIds->all())
        ->get()
        ->each(fn (User $user) => SendAccountDigest::dispatch($user));

    $this->info($userIds->count().' digest job(s) queued.');
})->purpose('Queue the digest of every account whose local time is 08:00 and whose frequency matches the day');

// Purge knowledge trash daily at 3 AM.
Schedule::command('knowledge:purge-trash')->dailyAt('03:00');

// Purge old knowledge exports daily at 3:30 AM.
Schedule::command('knowledge:prune-exports')->dailyAt('03:30');

// Digests: the command only queues jobs; the job decides whether to send.
Schedule::command('notifications:send-digests')->hourly();
