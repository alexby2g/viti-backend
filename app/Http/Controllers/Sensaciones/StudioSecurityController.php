<?php

namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use Laravel\Sanctum\PersonalAccessToken;
use App\Models\Usuario;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class StudioSecurityController extends Controller
{
    private const FAILED_ACTIONS = ['inicio_sesion_fallido', 'inicio_sesion_nativo_fallido'];

    private const SECURITY_ACTIONS = [
        'inicio_sesion',
        'inicio_sesion_nativo',
        'inicio_sesion_fallido',
        'inicio_sesion_nativo_fallido',
        'cierre_sesion',
        'sesion_nativa_revocada',
        'sesiones_nativas_otras_revocadas',
        'sesiones_nativas_todas_revocadas',
        'sesion_admin_revocada',
        'sesiones_usuario_revocadas',
        'usuario_creado',
        'usuario_actualizado',
        'usuario_permisos_actualizados',
        'usuario_negocio_actualizado',
        'usuario_negocio_desactivado',
    ];

    private const LABELS = [
        'inicio_sesion' => 'Inicio de sesión web',
        'inicio_sesion_nativo' => 'Inicio de sesión de escritorio o móvil',
        'inicio_sesion_fallido' => 'Acceso web rechazado',
        'inicio_sesion_nativo_fallido' => 'Acceso de aplicación rechazado',
        'cierre_sesion' => 'Cierre de sesión',
        'sesion_nativa_revocada' => 'Sesión de dispositivo revocada',
        'sesiones_nativas_otras_revocadas' => 'Otras sesiones cerradas',
        'sesiones_nativas_todas_revocadas' => 'Todas las sesiones cerradas',
        'sesion_admin_revocada' => 'Sesión revocada por administración',
        'sesiones_usuario_revocadas' => 'Sesiones del usuario cerradas por administración',
        'usuario_creado' => 'Usuario creado',
        'usuario_actualizado' => 'Usuario actualizado',
        'usuario_permisos_actualizados' => 'Permisos o estado modificados',
        'usuario_negocio_actualizado' => 'Acceso a negocio actualizado',
        'usuario_negocio_desactivado' => 'Acceso a negocio desactivado',
    ];

    private function enabled(): void
    {
        abort_unless(config('sensaciones.enabled'), 404);
        abort_unless(DB::getSchemaBuilder()->hasTable('auditoria'), 503, 'El registro de seguridad no está disponible.');
        abort_unless(DB::getSchemaBuilder()->hasTable('personal_access_tokens'), 503, 'El registro de sesiones no está disponible.');
    }

    private function nativeTokens()
    {
        return DB::table('personal_access_tokens as t')
            ->join('usuarios as u', 'u.id', '=', 't.tokenable_id')
            ->where('t.tokenable_type', (new Usuario())->getMorphClass())
            ->where('t.name', 'like', 'viti-native:%');
    }

    public function overview(Request $request): JsonResponse
    {
        $this->enabled();

        $dayAgo = now()->subDay();
        $failed = DB::table('auditoria')
            ->whereIn('accion', self::FAILED_ACTIONS)
            ->where('created_at', '>=', $dayAgo);

        $successfulLogins = DB::table('auditoria')
            ->whereIn('accion', ['inicio_sesion', 'inicio_sesion_nativo'])
            ->where('created_at', '>=', $dayAgo)
            ->count();

        $activeSessions = $this->nativeTokens()
            ->where(function ($query): void {
                $query->whereNull('t.expires_at')->orWhere('t.expires_at', '>', now());
            })
            ->count();

        $suspiciousIps = (clone $failed)
            ->where('created_at', '>=', now()->subMinutes(15))
            ->whereNotNull('ip')
            ->select('ip', DB::raw('COUNT(*) as attempts'), DB::raw('MAX(created_at) as last_attempt'))
            ->groupBy('ip')
            ->havingRaw('COUNT(*) >= ?', [5])
            ->orderByDesc('attempts')
            ->limit(10)
            ->get()
            ->map(fn ($row): array => [
                'ip' => $row->ip,
                'attempts' => (int) $row->attempts,
                'last_attempt' => $row->last_attempt,
            ])
            ->values();

        $recentFailures = $this->auditRows(self::FAILED_ACTIONS, now()->subDays(7), 20);
        $recentActivity = $this->auditRows(self::SECURITY_ACTIONS, now()->subDays(30), 20);
        $adminAlerts = $this->auditRows([
            'usuario_permisos_actualizados',
            'sesion_admin_revocada',
            'sesiones_usuario_revocadas',
            'usuario_negocio_actualizado',
            'usuario_negocio_desactivado',
        ], now()->subDay(), 10);

        return response()->json([
            'summary' => [
                'failed_logins_24h' => (clone $failed)->count(),
                'successful_logins_24h' => $successfulLogins,
                'active_native_sessions' => $activeSessions,
                'suspicious_ips_15m' => $suspiciousIps->count(),
            ],
            'alerts' => $suspiciousIps,
            'recent_failures' => $recentFailures,
            'admin_alerts' => $adminAlerts,
            'recent_activity' => $recentActivity,
            'thresholds' => [
                'repeated_failures' => 5,
                'window_minutes' => 15,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function sessions(Request $request): JsonResponse
    {
        $this->enabled();
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = $this->nativeTokens()
            ->where(function ($query): void {
                $query->whereNull('t.expires_at')->orWhere('t.expires_at', '>', now());
            })
            ->select([
            't.id',
            't.name',
            't.abilities',
            't.created_at',
            't.last_used_at',
            't.expires_at',
            'u.id as user_id',
            'u.nombre',
            'u.apellido',
            'u.usuario',
            'u.rol',
            'u.estado',
        ]);

        if (!empty($filters['q'])) {
            $term = '%' . str_replace(['%', '_'], ['\\%', '\\_'], strtolower(trim($filters['q']))) . '%';
            $query->where(function ($nested) use ($term): void {
                $nested->whereRaw('LOWER(u.nombre) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(u.apellido) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(u.usuario) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(u.rol) LIKE ?', [$term]);
            });
        }

        $currentToken = $request->user()->currentAccessToken();
        $currentTokenId = $currentToken instanceof PersonalAccessToken ? (int) $currentToken->getKey() : null;
        $page = $query->orderByDesc('t.last_used_at')
            ->orderByDesc('t.created_at')
            ->paginate((int) ($filters['per_page'] ?? 30))
            ->through(fn ($row): array => $this->presentSession($row, $currentTokenId));

        return response()->json($page)->header('Cache-Control', 'private, no-store');
    }

    public function revokeSession(Request $request, int $tokenId): JsonResponse
    {
        $this->enabled();
        $this->confirmCurrentPassword($request);

        $token = PersonalAccessToken::query()
            ->whereKey($tokenId)
            ->where('name', 'like', 'viti-native:%')
            ->firstOrFail();

        $target = $token->tokenable;
        abort_unless($target instanceof Usuario, 404, 'La sesión no pertenece a una cuenta de VITI.');

        $currentToken = $request->user()->currentAccessToken();
        $currentTokenId = $currentToken instanceof PersonalAccessToken ? (int) $currentToken->getKey() : null;
        abort_if($currentTokenId && $currentTokenId === (int) $token->id, 422, 'No puedes revocar la sesión que estás usando para administrar Nexora.');

        $details = $this->sessionDetails($token->name, $token->abilities);
        Audit::log($request, 'sesion_admin_revocada', $target, 'El superadministrador revocó una sesión de dispositivo.', [
            'sesion_id' => (int) $token->id,
            'usuario_objetivo_id' => (int) $target->id,
            'plataforma' => $details['platform'],
            'dispositivo_hash' => $details['device_hash'],
        ]);
        $token->delete();

        return response()->json(['message' => 'La sesión del dispositivo fue revocada correctamente.']);
    }

    public function revokeUserSessions(Request $request, int $userId): JsonResponse
    {
        $this->enabled();
        $this->confirmCurrentPassword($request);

        $target = Usuario::query()->findOrFail($userId);
        $query = $target->tokens()->where('name', 'like', 'viti-native:%');
        $currentToken = $request->user()->currentAccessToken();
        $currentTokenId = $currentToken instanceof PersonalAccessToken ? (int) $currentToken->getKey() : null;

        if ((int) $request->user()->id === (int) $target->id && $currentTokenId) {
            $query->where('id', '!=', $currentTokenId);
        }

        $count = (clone $query)->count();
        Audit::log($request, 'sesiones_usuario_revocadas', $target, 'El superadministrador cerró las sesiones nativas de una cuenta.', [
            'usuario_objetivo_id' => (int) $target->id,
            'cantidad' => $count,
            'sesion_actual_conservada' => (int) $request->user()->id === (int) $target->id && (bool) $currentTokenId,
        ]);
        $query->delete();

        return response()->json([
            'message' => $count === 1 ? 'Se cerró 1 sesión del usuario.' : "Se cerraron {$count} sesiones del usuario.",
            'revoked' => $count,
        ]);
    }

    public function export(Request $request)
    {
        $this->enabled();
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if (!empty($filters['from']) && !empty($filters['to'])) {
            abort_if($filters['from'] > $filters['to'], 422, 'El rango de fechas no es válido.');
        }

        $rows = DB::table('auditoria as a')
            ->leftJoin('usuarios as u', 'u.id', '=', 'a.usuario_id')
            ->whereIn('a.accion', self::SECURITY_ACTIONS)
            ->when($filters['from'] ?? null, fn ($query, $date) => $query->whereDate('a.created_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($query, $date) => $query->whereDate('a.created_at', '<=', $date))
            ->select([
                'a.accion',
                'a.descripcion',
                'a.ip',
                'a.created_at',
                'a.datos',
                'u.nombre',
                'u.apellido',
                'u.usuario',
            ])
            ->orderByDesc('a.created_at')
            ->limit(2000)
            ->get();

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ['Fecha', 'Evento', 'Usuario', 'Descripción', 'IP', 'Motivo']);
            foreach ($rows as $row) {
                $details = is_array($row->datos) ? $row->datos : (json_decode((string) $row->datos, true) ?: []);
                $name = trim(($row->nombre ?? '') . ' ' . ($row->apellido ?? ''));
                if ($name === '') $name = $row->usuario ?: 'Cuenta no identificada';
                $reason = $this->reasonLabel((string) ($details['motivo'] ?? ''));
                fputcsv($output, array_map([$this, 'safeCsvCell'], [
                    $row->created_at,
                    self::LABELS[$row->accion] ?? $row->accion,
                    $name,
                    $row->descripcion,
                    $row->ip,
                    $reason,
                ]));
            }
            fclose($output);
        }, 'nexora-seguridad-' . now()->format('Ymd-His') . '.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function auditRows(array $actions, $since, int $limit): array
    {
        return DB::table('auditoria as a')
            ->leftJoin('usuarios as u', 'u.id', '=', 'a.usuario_id')
            ->whereIn('a.accion', $actions)
            ->where('a.created_at', '>=', $since)
            ->select([
                'a.id',
                'a.accion',
                'a.descripcion',
                'a.ip',
                'a.created_at',
                'a.datos',
                'u.nombre',
                'u.apellido',
                'u.usuario',
            ])
            ->orderByDesc('a.created_at')
            ->limit($limit)
            ->get()
            ->map(function ($row): array {
                $details = is_array($row->datos) ? $row->datos : (json_decode((string) $row->datos, true) ?: []);
                $name = trim(($row->nombre ?? '') . ' ' . ($row->apellido ?? ''));
                if ($name === '') $name = $row->usuario ?: 'Cuenta no identificada';

                return [
                    'id' => (int) $row->id,
                    'action' => $row->accion,
                    'label' => self::LABELS[$row->accion] ?? $row->accion,
                    'description' => $row->descripcion,
                    'actor' => $name,
                    'ip' => $row->ip,
                    'reason' => $this->reasonLabel((string) ($details['motivo'] ?? '')),
                    'created_at' => $row->created_at,
                ];
            })
            ->values()
            ->all();
    }

    private function presentSession(object $row, ?int $currentTokenId): array
    {
        $details = $this->sessionDetails((string) $row->name, $row->abilities);
        return [
            'id' => (int) $row->id,
            'user_id' => (int) $row->user_id,
            'user_name' => trim(($row->nombre ?? '') . ' ' . ($row->apellido ?? '')),
            'username' => $row->usuario,
            'role' => $row->rol,
            'user_status' => $row->estado,
            'platform' => $details['platform'],
            'device_label' => $details['device_label'],
            'created_at' => $row->created_at,
            'last_used_at' => $row->last_used_at,
            'expires_at' => $row->expires_at,
            'current_user' => $currentTokenId !== null && $currentTokenId === (int) $row->id,
        ];
    }

    private function sessionDetails(string $name, mixed $abilities): array
    {
        $abilities = is_array($abilities) ? $abilities : (json_decode((string) $abilities, true) ?: []);
        $platform = 'desconocida';
        foreach ($abilities as $ability) {
            if (str_starts_with((string) $ability, 'platform:')) {
                $platform = substr((string) $ability, strlen('platform:'));
                break;
            }
        }
        $deviceHash = hash('sha256', $name);
        return [
            'platform' => $platform,
            'device_hash' => $deviceHash,
            'device_label' => 'Dispositivo · ' . strtoupper(substr($deviceHash, 0, 6)),
        ];
    }

    private function reasonLabel(string $reason): string
    {
        return match ($reason) {
            'credenciales_invalidas' => 'Credenciales incorrectas',
            'codigo_administrativo_incorrecto' => 'Código administrativo incorrecto',
            default => $reason !== '' ? 'Intento rechazado' : '',
        };
    }

    private function confirmCurrentPassword(Request $request): void
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
        ], [
            'current_password.required' => 'Confirma la contraseña actual para continuar.',
        ]);
        abort_unless(Hash::check($data['current_password'], (string) $request->user()->password), 422, 'La contraseña actual no es correcta.');
    }

    private function safeCsvCell(mixed $value): string
    {
        $cell = trim((string) ($value ?? ''));
        if ($cell !== '' && preg_match('/^[=+\-@]/', $cell)) $cell = "'" . $cell;
        return $cell;
    }
}
