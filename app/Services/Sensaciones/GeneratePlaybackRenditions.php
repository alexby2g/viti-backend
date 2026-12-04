<?php
namespace App\Services\Sensaciones;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

final class GeneratePlaybackRenditions
{
    private const MAX_BYTES=262144000;
    private const MAX_DURATION=1800;

    private function run(array $args,int $timeout): string
    {
        $p=new Process($args);
        $p->setTimeout($timeout);
        $p->run();
        if (!$p->isSuccessful()) throw new RuntimeException('Video processing failed. Check FFmpeg availability and input compatibility.');
        return $p->getOutput();
    }

    private function probe(string $file,string $format='mov'): array
    {
        $raw=$this->run(['ffprobe','-v','error','-protocol_whitelist','file,pipe','-f',$format,'-select_streams','v:0','-show_streams','-show_format','-of','json',$file],30);
        $data=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        $stream=$data['streams'][0]??[];
        $w=(int)($stream['width']??0);$h=(int)($stream['height']??0);
        $duration=(float)($data['format']['duration']??0);
        foreach($stream['side_data_list']??[] as $side){
            if(abs((int)($side['rotation']??0))%180===90){[$w,$h]=[$h,$w];break;}
        }
        if($w<2||$h<2||$w>7680||$h>7680||$w*$h>33177600||!is_finite($duration)||$duration<0.5||$duration>self::MAX_DURATION)
            throw new RuntimeException('Video exceeds the processing limits or has invalid metadata.');
        return ['width'=>$w,'height'=>$h,'duration'=>$duration];
    }

    public function generate(int $id): array
    {
        if(!config('sensaciones.enabled') || !config('sensaciones.playback_renditions_enabled') || !Schema::hasColumn('sensaciones_media','playback_renditions'))
            throw new RuntimeException('Playback rendition feature is not enabled.');
        if(app()->isProduction() && config('filesystems.disks.private_uploads.driver')!=='s3')
            throw new RuntimeException('Persistent private storage is required.');
        $row=DB::table('sensaciones_media')->where('kind','video')->whereNull('deleted_at')->find($id);
        if(!$row || !empty($row->playback_renditions)) throw new RuntimeException('Video not found or renditions already generated.');
        if(!preg_match('~^sensaciones/(media|imports)/[^\\\\]+$~D',(string)$row->path)||in_array('..',explode('/',$row->path),true))
            throw new RuntimeException('Unmanaged original.');
        $disk=Storage::disk('private_uploads');
        if(!$disk->exists($row->path)||$disk->size($row->path)>self::MAX_BYTES)throw new RuntimeException('Original unavailable or too large.');
        $dir=sys_get_temp_dir().'/nexora-rendition-'.Str::uuid();
        if(!mkdir($dir,0700)) throw new RuntimeException('Unable to allocate temporary storage.');
        $original=$dir.'/original';$created=[];$manifest=[];$committed=false;
        try{
            $input=$disk->readStream($row->path);
            if(!is_resource($input))throw new RuntimeException('Unable to read original.');
            $output=fopen($original,'xb');
            if(!$output){fclose($input);throw new RuntimeException('Unable to create local source.');}
            try{$bytes=stream_copy_to_stream($input,$output,self::MAX_BYTES+1);}
            finally{fclose($input);fclose($output);}
            if(!$bytes||$bytes>self::MAX_BYTES)throw new RuntimeException('Original exceeds processing limit.');
            $format=match($row->mime){'video/mp4'=>'mov','video/webm'=>'matroska',default=>throw new RuntimeException('Unsupported video format.')};
            $info=$this->probe($original,$format);
            $rates=[360=>'750k',480=>'1200k',720=>'2500k',1080=>'4000k'];
            foreach(PlaybackRenditions::HEIGHTS as $h){
                // Keep the original when it is smaller; never upscale.
                if($h>=$info['height']||$info['width']*$h/$info['height']>3840)continue;
                $out=$dir.'/'.$h.'.mp4';
                $this->run(['ffmpeg','-nostdin','-hide_banner','-loglevel','error','-protocol_whitelist','file,pipe','-f',$format,'-threads','1','-i',$original,
                    '-map','0:v:0','-map','0:a:0?','-map_metadata','-1','-map_chapters','-1',
                    '-vf','scale=-2:'.$h.',setsar=1','-c:v','libx264','-preset','veryfast','-threads','1','-pix_fmt','yuv420p','-b:v',$rates[$h],
                    '-c:a','aac','-b:a','128k','-movflags','+faststart','-fs',(string)self::MAX_BYTES,'-n',$out],3600);
                $check=$this->probe($out);
                if($check['height']!==$h||abs($check['duration']-$info['duration'])>max(0.5,$info['duration']*0.002)||filesize($out)>self::MAX_BYTES)
                    throw new RuntimeException('Output verification failed.');
                $key='sensaciones/renditions/'.$id.'/'.Str::uuid().'-'.$h.'.mp4';
                $created[]=$key;
                $stream=fopen($out,'rb');
                if(!$stream)throw new RuntimeException('Unable to read rendition.');
                try{if(!$disk->put($key,$stream,['ContentType'=>'video/mp4']))throw new RuntimeException('Rendition upload failed.');}
                finally{fclose($stream);}
                $manifest[$h]=$key;unlink($out);
            }
            if(!$manifest) return [];
            DB::transaction(function()use($id,$row,$manifest){
                $current=DB::table('sensaciones_media')->where('kind','video')->whereNull('deleted_at')->lockForUpdate()->find($id);
                if(!$current||$current->path!==$row->path||!empty($current->playback_renditions))throw new RuntimeException('Video changed during processing.');
                DB::table('sensaciones_media')->where('id',$id)->update(['playback_renditions'=>json_encode($manifest,JSON_THROW_ON_ERROR)]);
            });
            $committed=true;
            return array_keys($manifest);
        }finally{
            if(!$committed)foreach($created as $key){try{$disk->delete($key);}catch(\Throwable $e){report($e);}}
            foreach(glob($dir.'/*')?:[] as $file){if(is_file($file))unlink($file);}
            rmdir($dir);
        }
    }
}
