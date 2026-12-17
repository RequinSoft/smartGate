<?php

use App\Jobs\PollDevice;
use App\Jobs\RunBackup;
use App\Jobs\SyncHikCentral;
use App\Models\Device;
use App\Models\HikCentralSync;
use App\Models\User;
use App\Services\ImportPeople;
use App\Support\Audit;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;

Artisan::command('smartgate:admin {email} {--name=Administrador}', function () {
    $password = $this->secret('Contraseña del administrador (mínimo 12 caracteres)');
    Validator::make(['email' => $this->argument('email'), 'password' => $password], [
        'email' => 'required|email|unique:users,email', 'password' => 'required|string|min:12|max:128',
    ])->validate();
    DB::transaction(function () use ($password) {
        if (! User::exists()) {
            (new RoleSeeder)->run();
        }
        $user = User::create(['name' => $this->option('name'), 'email' => $this->argument('email'), 'password' => $password]);
        $user->assignRole('Administrador');
        Audit::record('admin.created', $user);
    });
    $this->info('Administrador creado sin contraseña predeterminada.');
})->purpose('Crear un administrador mediante contraseña interactiva');

Artisan::command('smartgate:import-people', function (ImportPeople $import) {
    if (! HikCentralSync::enabled()->whereKey('people')->exists()) {
        $this->error('La sincronización de personas está deshabilitada en Configuración > HikCentral.');

        return 1;
    }
    $this->info('Personal importado: '.$import->run());
})->purpose('Importar personal de HikCentral; los errores detienen la importación');

Schedule::call(function () {
    Device::where('read_enabled', true)->each(fn (Device $device) => PollDevice::dispatch($device->id));
})->name('smartgate-poll')->everyMinute()->withoutOverlapping();
Schedule::job(new RunBackup)->dailyAt('02:00');
Schedule::call(SyncHikCentral::dispatchDue(...))->name('smartgate-hikcentral-sync')->everyMinute()->withoutOverlapping();
// Safety nets for events uploaded late: yesterday and today at the end of each day, the whole week on Saturday night.
Schedule::call(fn () => SyncHikCentral::dispatchEventsCatchUp(1))->name('smartgate-hikcentral-events-daily')->dailyAt('23:59');
Schedule::call(fn () => SyncHikCentral::dispatchEventsCatchUp(7))->name('smartgate-hikcentral-events-weekly')->saturdays()->at('23:59');
Schedule::command('backup:clean')->dailyAt('03:00')->withoutOverlapping();
Schedule::command('backup:monitor')->dailyAt('04:00')->withoutOverlapping();
