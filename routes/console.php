<?php

use App\Models\SystemBackup;
use App\Services\Sensaciones\MediaTrashService;
use App\Services\{AgrAutopilotService,AgrPermissionService,AgrSystemGuardService,AgrWatchdogService,DatabaseBackupService};
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('viti:backup-database {--force : Crea una copia aunque exista un respaldo verificado reciente}', function (): int {
    $recent = SystemBackup::query()
        ->where('status','verified')
        ->whereNotNull('verified_at')
        ->where('verified_at','>=',now()->subHours(20))
        ->latest('verified_at')
        ->first();

    if ($recent && !$this->option('force')) {
        $this->info('VITI ya tiene un respaldo verificado reciente (#'.$recent->id.'). No se crea una copia redundante.');
        return 0;
    }

    $this->info('Creando respaldo lógico de PostgreSQL y verificando su integridad...');

    try {
        $backup = app(DatabaseBackupService::class)->create('scheduled',null);
        $this->info('Respaldo #'.$backup->id.' verificado correctamente.');
        return 0;
    } catch (Throwable $e) {
        report($e);
        $this->error('El respaldo automático no pudo completarse. Revisa Salud del sistema y los logs del backend.');
        return 1;
    }
})->purpose('Crea y verifica un respaldo privado de la base PostgreSQL de VITI.');

Artisan::command('agr:autopilot {--force : Ejecuta el análisis aunque el intervalo configurado no haya pasado}', function (AgrAutopilotService $autopilot, AgrPermissionService $permissions, AgrSystemGuardService $guard, AgrWatchdogService $watchdog): int {
    if (!config('agr.autopilot.enabled', true)) {
        $this->warn('AGR Autopilot está deshabilitado por configuración.');
        return 0;
    }

    $watchdog->beat();
    $snapshot = $autopilot->run($permissions);
    $guardScan = $guard->scan();

    $this->info('AGR Autopilot: '.$snapshot['message']);
    $this->line('Salud operativa: '.$snapshot['health'].' | Salud técnica: '.$guardScan['status'].' ('.$guardScan['score'].'/100)');
    $this->line('Watchdog: activo');
    $this->line('Prioridades detectadas: '.count($snapshot['priorities']));
    $this->line('Anomalías técnicas: '.count($guardScan['anomalies']));
    $this->line('Advertencias técnicas: '.count($guardScan['warnings']));

    foreach ($snapshot['priorities'] as $priority) {
        $this->line(' - ['.strtoupper($priority['severity']).'] '.$priority['title'].': '.$priority['message']);
    }
    foreach ($guardScan['anomalies'] as $anomaly) {
        $this->line(' - [GUARD '.strtoupper($anomaly['severity']).'] '.$anomaly['title'].': '.$anomaly['message']);
    }

    $this->line('Modo: '.$snapshot['mode'].' | Escrituras de negocio: bloqueadas.');
    return $guardScan['status'] === 'critical' ? 1 : 0;
})->purpose('Analiza VITI de forma autónoma, comprueba salud técnica y mantiene el heartbeat de AGR.');

Artisan::command('agr:watchdog', function (AgrWatchdogService $watchdog): int {
    $status = $watchdog->check();
    $this->info('AGR Watchdog: '.$status['status']);
    $this->line($status['message']);
    $this->line('Último heartbeat: '.($status['last_heartbeat'] ?? 'nunca'));
    return in_array($status['status'], ['critical'], true) ? 1 : 0;
})->purpose('Comprueba que AGR siga ejecutándose dentro del intervalo esperado.');

Artisan::command('nexora:purge-trash', function (MediaTrashService $trash): int {
    $result = $trash->purgeExpired();
    $this->info('Papelera Nexora: '.$result['deleted_count'].' eliminados, '.$result['failed_count'].' pendientes de reintento.');
    return $result['failed_count'] > 0 ? 1 : 0;
})->purpose('Elimina definitivamente los medios de Nexora que superaron siete días en la papelera.');

// Requiere un runner de Laravel Scheduler activo en la infraestructura.
Schedule::command('nexora:purge-trash')
    ->dailyAt('04:45')
    ->withoutOverlapping(60);

Schedule::command('viti:backup-database')
    ->dailyAt('04:15')
    ->withoutOverlapping(60);

Schedule::command('agr:autopilot')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10);

Schedule::command('agr:watchdog')
    ->everyTenMinutes()
    ->withoutOverlapping(5);

Schedule::command('sanctum:prune-expired --hours=24')->daily();


Artisan::command('nexora:security-digest', function (): int {
    $sent=app(\App\Services\Sensaciones\SecurityDigestService::class)->run();
    $this->info('Resúmenes aceptados por proveedor: '.$sent);
    return 0;
})->purpose('Envía resúmenes de seguridad a administradores que dieron su consentimiento.');

Schedule::command('nexora:security-digest')->dailyAt('08:00')->withoutOverlapping(60);

Artisan::command('nexora:prepare-playback {id : Identificador de un video Nexora} {--apply : Autoriza generar archivos derivados}', function (): int {
    if(!$this->option('apply')){$this->warn('Sin cambios. Usa --apply en un entorno de procesamiento autorizado con FFmpeg y ffprobe.');return 0;}
    $id=filter_var($this->argument('id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if(!$id){$this->error('Identificador inválido.');return 1;}
    try{
        $heights=app(\App\Services\Sensaciones\GeneratePlaybackRenditions::class)->generate($id);
        $this->info($heights?'Calidades verificadas: '.implode(', ',$heights):'El original no requiere versiones de menor resolución.');
        return 0;
    }catch(Throwable $e){$this->error('No se completó el procesamiento de las calidades. El original no fue modificado.');return 1;}
})->purpose('Genera versiones de reproducción de un video; ejecutar fuera del servidor web.');
