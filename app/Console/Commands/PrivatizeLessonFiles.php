<?php

namespace App\Console\Commands;

use App\Support\LessonFileStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** One-off: moves lesson files uploaded before the private-disk change out of the publicly served disk. */
class PrivatizeLessonFiles extends Command
{
    protected $signature = 'lessons:privatize';

    protected $description = 'Move lesson uploads from the public disk to the private disk';

    public function handle(): int
    {
        $public = Storage::disk('public');
        $private = Storage::disk('local');
        $moved = 0;

        foreach ($public->files(LessonFileStore::DIR) as $path) {
            $private->put($path, $public->readStream($path));
            $public->delete($path);
            $moved++;
        }
        $this->info("Moved {$moved} lesson file(s) to the private disk.");

        return self::SUCCESS;
    }
}
