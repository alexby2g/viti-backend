<?php
namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class CloudManagerController extends Controller
{
    private const PREFIX='nexora/customer-deliveries/';
    private const MAX_KEYS=101;
    public static function registered(): array {
        $result=[];
        foreach(['materials'=>'nexora_customer_attachments','deliveries'=>'nexora_customer_deliveries','creator_uploads'=>'nexora_creator_uploads'] as $key=>$table){
            $result[$key]=null;
            if(!Schema::hasTable($table))continue;
            $query=DB::table($table);
            $result[$key]=['files'=>$query->count(),'bytes'=>(int)$query->sum('bytes')];
            if($key==='deliveries'){
                $result[$key]['limit_bytes']=262144000;
                $result[$key]['limit_files']=100;
                $result[$key]['withdrawn_files']=$query->clone()->where('status','withdrawn')->count();
                $result[$key]['withdrawn_bytes']=(int)$query->clone()->where('status','withdrawn')->sum('bytes');
            }
        }
        return $result;
    }
    public static function compareDeliveryInventory(iterable $rows,array $objects,bool $truncated): array {
        $registered=[];$invalid=0;
        foreach($rows as $row){
            $path=$row->path??null;
            if(!is_string($path)||!str_starts_with($path,self::PREFIX)||isset($registered[$path])){$invalid++;continue;}
            $registered[$path]=(int)$row->bytes;
        }
        $seen=[];$bytes=0;$orphan=0;$mismatch=0;
        foreach($objects as $object){
            $key=$object['Key']??null;$size=$object['Size']??null;
            if(!is_string($key)||!str_starts_with($key,self::PREFIX)||!is_int($size)||$size<0||isset($seen[$key]))throw new \RuntimeException('Invalid inventory response');
            $seen[$key]=true;$bytes+=$size;
            if(!array_key_exists($key,$registered))$orphan++;
            elseif($registered[$key]!==$size)$mismatch++;
        }
        return ['scope'=>'delivery_prefix','connection_verified'=>true,'complete'=>!$truncated&&$invalid===0,
            'objects_seen'=>count($seen),'bytes_seen'=>$bytes,'unregistered_candidates'=>$orphan,
            'missing_candidates'=>$truncated?null:count(array_diff_key($registered,$seen)),
            'size_mismatches'=>$mismatch,'invalid_registered_references'=>$invalid,
            'account_usage_verified'=>false,'public_access_verified'=>false,'checked_at'=>now()->toIso8601String()];
    }
    public function auditDeliveries(){
        abort_unless(config('sensaciones.enabled')&&Schema::hasTable('nexora_customer_deliveries'),404);
        $config=config('filesystems.disks.private_uploads',[]);
        abort_unless(($config['driver']??null)==='s3'&&!empty($config['bucket'])&&!empty($config['endpoint'])&&!empty($config['key'])&&!empty($config['secret']),503,'Almacenamiento privado no configurado.');
        try{
            $disk=Storage::disk('private_uploads');
            abort_unless($disk instanceof AwsS3V3Adapter,503);
            // Exactly one bounded request; no data reads, deletions or broad bucket scans.
            $result=$disk->getClient()->listObjectsV2(['Bucket'=>$config['bucket'],'Prefix'=>self::PREFIX,'MaxKeys'=>self::MAX_KEYS,'@http'=>['connect_timeout'=>4,'timeout'=>12]]);
            $objects=$result['Contents']??[];
            if(!is_array($objects)||count($objects)>self::MAX_KEYS)throw new \RuntimeException('Unexpected inventory size');
            $rows=DB::table('nexora_customer_deliveries')->select('path','bytes')->limit(self::MAX_KEYS+1)->get();
            $report=self::compareDeliveryInventory($rows,$objects,(bool)($result['IsTruncated']??false)||$rows->count()>100);
            return response()->json($report)->header('Cache-Control','private, no-store');
        }catch(\Throwable $e){
            // Do not send exception messages, credentials, paths or provider request details to clients.
            return response()->json(['message'=>'No se pudo verificar el prefijo privado. Revisa configuración y permisos de listado.','connection_verified'=>false,'account_usage_verified'=>false],503)->header('Cache-Control','private, no-store');
        }
    }
}
