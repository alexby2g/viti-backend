<?php

namespace App\Services\Sensaciones;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class MediaTrashService
{
    public const RETENTION_DAYS = 7;

    private function managedPath(string $path, string $prefix): bool
    {
        return str_starts_with($path, $prefix)
            && !str_contains($path, chr(92))
            && !in_array('..', explode('/', $path), true);
    }

    private function ensureUnreferenced(int $id): void
    {
        if (Schema::hasTable('sensaciones_settings')) {
            $row = DB::table('sensaciones_settings')->find(1);
            if ($row) {
                $settings = json_decode($row->settings, true);
                if (!is_array($settings)) {
                    throw new RuntimeException('No se pudieron comprobar las referencias de identidad visual.');
                }
                if ((int) ($settings['logo_id'] ?? 0) === $id || (int) ($settings['intro_id'] ?? 0) === $id) {
                    throw new RuntimeException('El contenido sigue utilizado por la identidad visual.');
                }
            }
        }

        if (Schema::hasTable('sensaciones_collections')) {
            foreach (DB::table('sensaciones_collections')->get(['title', 'media_ids', 'cover_id']) as $collection) {
                $ids = json_decode($collection->media_ids, true);
                if (!is_array($ids)) {
                    throw new RuntimeException('No se pudieron comprobar las referencias de álbumes y proyectos.');
                }
                if (in_array($id, array_map('intval', $ids), true) || (int) ($collection->cover_id ?? 0) === $id) {
                    throw new RuntimeException('El contenido sigue vinculado a «'.$collection->title.'».');
                }
            }
        }
    }

    public function permanentlyDelete(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $row = DB::table('sensaciones_media')
                ->where('id', $id)
                ->whereNotNull('deleted_at')
                ->lockForUpdate()
                ->first();

            if (!$row) {
                return false;
            }

            if (app()->isProduction() && config('filesystems.disks.private_uploads.driver') !== 's3') {
                throw new RuntimeException('El almacenamiento privado persistente no está disponible.');
            }

            $this->ensureUnreferenced($id);
            $mediaPath = (string) $row->path;
            if (!$this->managedPath($mediaPath, 'sensaciones/media/') && !$this->managedPath($mediaPath, 'sensaciones/imports/')) {
                throw new RuntimeException('La ubicación del archivo no pertenece al almacenamiento audiovisual administrado.');
            }

            $paths = array_values(PlaybackRenditions::paths($row));
            if (!empty($row->poster_path)) {
                $posterPath = (string) $row->poster_path;
                if (!$this->managedPath($posterPath, 'sensaciones/posters/')) {
                    throw new RuntimeException('La ubicación de la portada no es válida.');
                }
                $paths[] = $posterPath;
            }
            // Delete the poster first; keep the original available if R2 rejects a later delete.
            $paths[] = $mediaPath;

            $disk = Storage::disk('private_uploads');
            foreach ($paths as $path) {
                if ($disk->exists($path) && !$disk->delete($path)) {
                    throw new RuntimeException('El almacenamiento no confirmó la eliminación de '.$path.'.');
                }
            }

            if (Schema::hasTable('sensaciones_uploads')) {
                DB::table('sensaciones_uploads')->where('media_id', $id)->delete();
            }
            if (Schema::hasTable('sensaciones_import_items')) {
                DB::table('sensaciones_import_items')->where('kind', 'media')->where('target_id', $id)->delete();
            }

            DB::table('sensaciones_media')->where('id', $id)->delete();
            return true;
        });
    }

    private function deleteMatching($query): array
    {
        $deleted = 0;
        $failed = [];

        $query->orderBy('id')->chunkById(100, function ($rows) use (&$deleted, &$failed): void {
            foreach ($rows as $row) {
                try {
                    if ($this->permanentlyDelete((int) $row->id)) {
                        $deleted++;
                    }
                } catch (\Throwable $e) {
                    report($e);
                    $failed[] = (int) $row->id;
                }
            }
        });

        return ['deleted_count' => $deleted, 'failed_count' => count($failed), 'failed_ids' => $failed];
    }

    public function purgeExpired(): array
    {
        $cutoff = now()->subDays(self::RETENTION_DAYS);
        $result = $this->deleteMatching(
            DB::table('sensaciones_media')->whereNotNull('deleted_at')->where('deleted_at', '<=', $cutoff)
        );

        if ($result['deleted_count'] || $result['failed_count']) {
            logger()->info('Nexora media trash purge completed.', [
                'deleted_count' => $result['deleted_count'],
                'failed_count' => $result['failed_count'],
            ]);
        }

        return $result;
    }

    public function emptyTrash(): array
    {
        return $this->deleteMatching(
            DB::table('sensaciones_media')->whereNotNull('deleted_at')
        );
    }
}
