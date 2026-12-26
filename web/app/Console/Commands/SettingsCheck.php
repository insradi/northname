<?php

namespace App\Console\Commands;

use App\Models\Setting;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Whether the saved settings open with this server's APP_KEY. A restored database with another APP_KEY looks fine until
 * the first registry call; infra/scripts/24-go-live.sh and 25-verify.sh ask before that. Prints names, never values.
 */
class SettingsCheck extends Command
{
    protected $signature = 'settings:check';

    protected $description = 'Check that every saved setting can be decrypted with this APP_KEY';

    public function handle(): int
    {
        $rows = Setting::query()->whereNotNull('value')->get(['group', 'key', 'value']);
        $locked = [];

        foreach ($rows as $row) {
            try {
                Crypt::decrypt((string) $row->value);
            } catch (DecryptException) {
                $locked[] = $row->group.'.'.$row->key;
            }
        }

        if ($locked !== []) {
            $this->error(count($locked).' of '.$rows->count().' saved settings don’t open with this APP_KEY: '.implode(', ', $locked).'. The .env and the database are from different installations.');

            return self::FAILURE;
        }

        $this->line($rows->count().' saved settings open with this APP_KEY');

        return self::SUCCESS;
    }
}
