<?php

namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Support\Audit;
use App\Support\SecuritySignals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class StudioSecurityNotificationsController extends Controller
{
    private function enabled(): void
    {
        abort_unless(config('sensaciones.enabled'), 404);
        abort_unless(DB::getSchemaBuilder()->hasTable('auditoria'), 503);
    }

    public function index(Request $request): JsonResponse
    {
        $this->enabled();
        $query = DB::table('auditoria as a')
            ->leftJoin('usuarios as actor', 'actor.id', '=', 'a.usuario_id')
            ->leftJoin('usuarios as target', function ($join) {
                $join->on('target.id', '=', 'a.entidad_id')->where('a.entidad_tipo', Usuario::class);
            })
            ->whereIn('a.accion', SecuritySignals::ACTIONS)
            ->where('a.created_at', '>=', now()->subDays(30));
        $rows = (clone $query)->orderByDesc('a.id')->limit(50)->get([
            'a.id','a.accion','a.descripcion','a.created_at','a.ip',
            'actor.usuario as actor','target.usuario as target',
        ]);
        return response()->json(['data'=>$rows->map(fn ($row) => [
            'id'=>(int) $row->id, 'action'=>$row->accion, 'description'=>$row->descripcion,
            'actor'=>$row->actor, 'target'=>$row->target, 'ip'=>$row->ip,
            'created_at'=>$row->created_at,
            'severity'=>$row->accion === 'nexora_repeated_login_failures' ? 'warning' : 'info',
        ])->values(), 'window_days'=>30, 'limit'=>50])->header('Cache-Control','private, no-store');
    }

    private function sessionsAvailable(): bool
    {
        if (config('session.driver') !== 'database') return false;
        $schema = DB::connection(config('session.connection'))->getSchemaBuilder();
        return $schema->hasTable(config('session.table', 'sessions'))
            && $schema->hasColumns(config('session.table', 'sessions'), ['id','user_id','last_activity']);
    }

    private function sessionRows()
    {
        return DB::connection(config('session.connection'))->table(config('session.table', 'sessions'));
    }

    public function webSessions(Request $request): JsonResponse
    {
        $this->enabled();
        if (!$this->sessionsAvailable()) return response()->json([
            'available'=>false, 'data'=>[], 'message'=>'El servidor no utiliza un registro de sesiones web en base de datos.',
        ])->header('Cache-Control','private, no-store');

        $current = $request->hasSession() ? $request->session()->getId() : null;
        $rows = $this->sessionRows()->whereNotNull('user_id')
            ->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime'))->timestamp)
            ->select('user_id')->selectRaw('COUNT(*) as total, MAX(last_activity) as last_activity')
            ->groupBy('user_id')->orderByDesc('last_activity')->limit(100)->get();
        $users = Usuario::query()->whereIn('id', $rows->pluck('user_id'))->get(['id','usuario','nombre','apellido','rol'])->keyBy('id');
        return response()->json(['available'=>true,'data'=>$rows->filter(fn ($row) => $users->has($row->user_id))->map(function ($row) use ($users, $request, $current) {
            $user = $users->get($row->user_id);
            return ['user_id'=>(int) $user->id,'username'=>$user->usuario,'name'=>trim($user->nombre.' '.$user->apellido),
                'role'=>$user->rol,'total'=>(int) $row->total,'last_activity'=>gmdate('c',(int) $row->last_activity),
                'preserves_current'=>$current !== null && (int) $request->user()->id === (int) $user->id];
        })->values()])->header('Cache-Control','private, no-store');
    }

    public function revokeWeb(Request $request, int $userId): JsonResponse
    {
        $this->enabled();
        abort_unless($this->sessionsAvailable(), 409, 'La revocación web requiere sesiones en base de datos.');
        abort_unless($request->user()->estado === 'activo', 403);
        $data = $request->validate([
            'current_password'=>['required','string','max:255'],
            'codigo_secreto'=>['required','string','max:120'],
        ]);
        $expected = (string) config('app.admin_secret');
        abort_if($expected === '', 503, 'No está configurado el código de seguridad administrativo.');
        if (!Hash::check($data['current_password'], (string) $request->user()->password) ||
            !hash_equals($expected, $data['codigo_secreto'])) {
            Audit::log($request, 'nexora_admin_reauth_failed', null, 'Se rechazó la confirmación de seguridad administrativa.');
            abort(422, 'No se pudo confirmar la contraseña y el código administrativo.');
        }
        $target = Usuario::query()->findOrFail($userId);
        $query = $this->sessionRows()->where('user_id', $target->id);
        if ($request->hasSession()) $query->where('id', '!=', $request->session()->getId());
        $count = $query->delete();
        Audit::log($request, 'nexora_web_sessions_revoked', $target, 'Se revocaron sesiones web desde el centro de seguridad.', ['count'=>$count]);
        return response()->json(['revoked'=>$count,'message'=>"Sesiones web revocadas: {$count}."]);
    }
}
