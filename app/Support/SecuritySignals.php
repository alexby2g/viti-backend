<?php

namespace App\Support;

use App\Models\Usuario;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SecuritySignals
{
    public const ACTIONS = [
        'nexora_device_first_seen', 'nexora_device_new', 'nexora_repeated_login_failures',
        'usuario_permisos_actualizados', 'usuario_negocio_actualizado',
        'usuario_negocio_desactivado', 'sesion_admin_revocada',
        'sesiones_usuario_revocadas', 'nexora_web_sessions_revoked',
        'nexora_admin_password_changed', 'nexora_admin_reauth_failed', 'nexora_two_factor_enabled', 'nexora_two_factor_disabled', 'nexora_two_factor_recovery_rotated', 'nexora_protection_preferences_updated',
    ];

    // These signals supplement existing authentication, never replace it.
    public static function login(Request $request, Usuario $user, string $channel, string $device): void
    {
        if (!config('sensaciones.enabled') || $device === '' || !$user->isPlatformAdmin()) return;
        try {
            $fingerprint = hash_hmac('sha256', $channel.':'.$device, (string) config('app.key'));
            $prior = DB::table('auditoria')
                ->where('entidad_tipo', Usuario::class)->where('entidad_id', $user->id)
                ->whereIn('accion', ['nexora_device_first_seen', 'nexora_device_new'])
                ->where('datos->channel', $channel);
            if ((clone $prior)->where('datos->device_fingerprint', $fingerprint)->exists()) return;
            $known = $prior->exists();
            Audit::log($request, $known ? 'nexora_device_new' : 'nexora_device_first_seen', $user,
                $known ? 'Acceso administrativo desde un navegador o dispositivo no registrado anteriormente.' : 'Primer navegador o dispositivo administrativo observado por Nexora.',
                ['channel'=>$channel, 'device_fingerprint'=>$fingerprint]);
        } catch (\Throwable $error) { report($error); }
    }

    public static function failedLogin(Request $request): void
    {
        if (!config('sensaciones.enabled') || !$request->ip()) return;
        try {
            $since = now()->subMinutes(15);
            $attempts = DB::table('auditoria')
                ->whereIn('accion', ['inicio_sesion_fallido','inicio_sesion_nativo_fallido'])
                ->where('ip', $request->ip())->where('created_at', '>=', $since)->count();
            if ($attempts < 5) return;
            if (DB::table('auditoria')->where('accion', 'nexora_repeated_login_failures')
                ->where('ip', $request->ip())->where('created_at', '>=', $since)->exists()) return;
            Audit::log($request, 'nexora_repeated_login_failures', null,
                'Se registraron varios accesos rechazados desde una misma IP.', ['attempts'=>$attempts]);
        } catch (\Throwable $error) { report($error); }
    }
}
