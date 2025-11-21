<?php

use App\Models\File;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('files:purge-expired', function () {
    $count = File::whereNotNull('expires_at')
        ->where('expires_at', '<', now())
        ->delete();

    $this->info("Purged {$count} expired files.");
})->purpose('Delete expired files from storage');
