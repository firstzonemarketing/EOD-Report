<?php

namespace Database\Seeders;

use App\Services\Portal;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(Portal $portal): void
    {
        $portal->transaction(function () use ($portal) {
            if (! $portal->records('settings')->exists()) {
                $portal->write('settings', 'default-week-start', [
                    'setting_name' => 'Week start',
                    'setting_value' => ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'][config('portal.week_start')],
                    'setting_type' => 'Approval', 'description' => 'Reporting week start day.',
                    'is_active' => true, 'configuration_code' => 'WEEK_START',
                ]);
            }
        });
    }
}
