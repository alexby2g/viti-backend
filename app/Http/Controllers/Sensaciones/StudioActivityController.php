<?php

namespace App\\Http\\Controllers\\Sensaciones;

use App\\Http\\Controllers\\Controller;
use Illuminate\\Http\\Request;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

class StudioActivityController extends Controller
{
    private const ACTIONS = [
        'nexora_media_created' => 'Contenido subido',
        'nexora_media_updated' => 'Contenido modificado',
        'nexora_media_published' => 'Contenido publicado',
        'nexora_media_unpublished' => 'Publicación retirada',
        'nexora_media_trashed' => 'Contenido enviado a la papelera',
        'nexora_media_restored' => 'Contenido restaurado',
        'nexora_media_trash_emptied' => 'Papelera vaciada',
        'nexora_media_delete_rejected' => 'Eliminación rechazada',
        'nexora_media_trash_empty_rejected' => 'Vaciado rechazado',
        'nexora_media_poster_updated' => 'Portada modificada',
        'nexora_brand_settings_updated' => 'Identidad visual modificada',
        'nexora_collection_created' => 'Álbum o proyecto creado',
        'nexora_collection_updated' => 'Álbum o proyecto modificado',
    ];

    private function enabled(): void
    {
        abort_unless(config('sensaciones.enabled'), 404);
    }

    public function index(Request $request)
    {
        $this->enabled();
        abort_unless(Schema::hasTable('auditoria'), 503, 'El registro de auditoría no está disponible.');

        $filters = $request->validate([
            'action' => 'nullable|string|in:' . implode(',', array_keys(self::ACTIONS)),
            'q' => 'nullable|string|max:120',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $hasUsers = Schema::hasTable('usuarios');
        $query = DB::table('auditoria as audit')
            ->whereIn('audit.accion', array_keys(self::ACTIONS));

        if ($hasUsers) {
            $query->leftJoin('usuarios as actor', 'actor.id', '=', 'audit.usuario_id')
                ->addSelect(
                    'actor.nombre as actor_nombre',
                    'actor.apellido as actor_apellido',
                    'actor.usuario as actor_usuario'
                );
        }

        $query->addSelect(
            'audit.id',
            'audit.usuario_id',
            'audit.accion',
            'audit.descripcion',
            'audit.datos',
            'audit.entidad_tipo',
            'audit.entidad_id',
            'audit.created_at'
        );

        if (!empty($filters['action'])) {
            $query->where('audit.accion', $filters['action']);
        }
        if (!empty($filters['from'])) {
            $query->whereDate('audit.created_at', '>=', $filters['from']);
        }
        if (!empty($filters['to'])) {
            $query->whereDate('audit.created_at', '<=', $filters['to']);
        }
        if (!empty($filters['q'])) {
            $term = '%' . str_replace(['%', '_'], ['\\%', '\\_'], mb_strtolower($filters['q'])) . '%';
            $query->where(function ($nested) use ($term, $hasUsers): void {
                $nested->whereRaw('LOWER(audit.descripcion) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(audit.accion) LIKE ?', [$term]);
                if ($hasUsers) {
                    $nested->orWhereRaw('LOWER(actor.nombre) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(actor.apellido) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(actor.usuario) LIKE ?', [$term]);
                }
            });
        }

        $perPage = (int) ($filters['per_page'] ?? 30);

        $result = $query->orderByDesc('audit.created_at')
            ->orderByDesc('audit.id')
            ->paginate($perPage)
            ->through(function ($row): array {
                $details = is_array($row->datos)
                    ? $row->datos
                    : (json_decode((string) $row->datos, true) ?: []);
                $actorName = trim(($row->actor_nombre ?? '') . ' ' . ($row->actor_apellido ?? ''));
                if ($actorName === '') {
                    $actorName = $row->actor_usuario ?? null;
                }
                if (!$actorName && $row->usuario_id) {
                    $actorName = 'Usuario #' . $row->usuario_id;
                }

                return [
                    'id' => (int) $row->id,
                    'action' => $row->accion,
                    'label' => self::ACTIONS[$row->accion] ?? 'Actividad',
                    'description' => $row->descripcion,
                    'actor_id' => $row->usuario_id ? (int) $row->usuario_id : null,
                    'actor_name' => $actorName ?: 'Sistema',
                    'entity_type' => $row->entidad_tipo,
                    'entity_id' => $row->entidad_id ? (int) $row->entidad_id : null,
                    'details' => $details,
                    'created_at' => $row->created_at,
                ];
            });

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }
}
