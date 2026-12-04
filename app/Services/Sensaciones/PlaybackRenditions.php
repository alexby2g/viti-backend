<?php
namespace App\Services\Sensaciones;

use RuntimeException;

final class PlaybackRenditions
{
    public const HEIGHTS = [360,480,720,1080];

    // Never trust arbitrary paths or expose storage keys in catalog responses.
    public static function paths($row): array
    {
        if (($row->kind ?? null) !== 'video' || empty($row->playback_renditions)) return [];
        $data=json_decode($row->playback_renditions,true);
        if (!is_array($data)) throw new RuntimeException('Invalid rendition manifest.');
        $out=[];
        foreach ($data as $height=>$path) {
            if (!in_array((int)$height,self::HEIGHTS,true) || (string)(int)$height!==(string)$height ||
                !is_string($path) || !preg_match('~^sensaciones/renditions/'.(int)$row->id.'/[a-f0-9-]{36}-(360|480|720|1080)\\.mp4$~D',$path) ||
                !str_ends_with($path,'-'.$height.'.mp4')) {
                throw new RuntimeException('Invalid rendition reference.');
            }
            $out[(int)$height]=$path;
        }
        ksort($out);
        return $out;
    }

    public static function qualities($row): array
    {
        if (!config('sensaciones.playback_renditions_enabled') || !$row) return [];
        try { return array_keys(self::paths($row)); }
        catch (RuntimeException $e) { return []; }
    }
}
