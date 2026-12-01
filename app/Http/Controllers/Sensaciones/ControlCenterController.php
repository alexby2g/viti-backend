<?php
namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ControlCenterController extends Controller
{
    public function show(Request $request) {
        $filters=$request->validate(['q'=>'nullable|string|max:80']);
        $tables=[];$counts=[];$profiles=null;$temporary=null;$usage=null;$cloudUsage=null;$database=false;
        $required=['nexora_community_proposals','nexora_community_assets','nexora_creator_profiles',
            'nexora_creator_works','nexora_creator_access','nexora_creator_submissions',
            'nexora_creator_uploads','nexora_creator_cloud_tickets','nexora_customer_attachments','nexora_customer_deliveries','nexora_delivery_quota_lock'];
        try {
            DB::connection()->getPdo();$database=true;
            foreach($required as $table)$tables[$table]=Schema::hasTable($table);
            $cloudUsage=CloudManagerController::registered();
            if($tables['nexora_community_proposals']){
                foreach(['pending','approved','rejected'] as $status)$counts['proposals_'.$status]=DB::table('nexora_community_proposals')->where('status',$status)->count();
            }
            if($tables['nexora_creator_profiles'])$counts['profiles']=DB::table('nexora_creator_profiles')->count();
            if($tables['nexora_community_assets']&&$tables['nexora_community_proposals'])$counts['visible_assets']=DB::table('nexora_community_assets as a')->join('nexora_community_proposals as p','p.id','=','a.proposal_id')->where('a.visible',true)->where('p.status','approved')->count();
            if($tables['nexora_creator_uploads']){
                $uploads=DB::table('nexora_creator_uploads');
                $usage=['files'=>$uploads->count(),'bytes'=>(int)$uploads->sum('bytes'),
                    'pending'=>$uploads->clone()->where('status','pending')->count(),
                    'rejected_bytes'=>(int)$uploads->clone()->where('status','rejected')->sum('bytes')];
            }
            if($tables['nexora_creator_cloud_tickets']){
                $tickets=DB::table('nexora_creator_cloud_tickets')->whereNull('upload_id');
                $active=$tickets->clone()->where('expires_at','>',now());
                $expired=$tickets->clone()->where('expires_at','<=',now());
                $temporary=['active'=>$active->count(),'reserved_bytes'=>(int)$active->sum('bytes'),
                    'expired'=>$expired->count(),'expired_declared_bytes'=>(int)$expired->sum('bytes')];
            }
            if($tables['nexora_creator_profiles']&&$tables['nexora_creator_uploads']){
                $query=DB::table('nexora_creator_profiles')->select('id','name','specialty','published');
                if(!empty($filters['q']))$query->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($filters['q']).'%']);
                $profiles=$query->orderBy('name')->orderBy('id')->paginate(20);
                $ids=$profiles->getCollection()->pluck('id');
                $used=DB::table('nexora_creator_uploads')->whereIn('profile_id',$ids)
                    ->selectRaw('profile_id, COUNT(*) as files, SUM(bytes) as bytes')->groupBy('profile_id')->get()->keyBy('profile_id');
                $reserved=$tables['nexora_creator_cloud_tickets']?DB::table('nexora_creator_cloud_tickets')
                    ->whereIn('profile_id',$ids)->whereNull('upload_id')->where('expires_at','>',now())
                    ->selectRaw('profile_id, COUNT(*) as files, SUM(bytes) as bytes')->groupBy('profile_id')->get()->keyBy('profile_id'):collect();
                $profiles->through(function($row)use($used,$reserved){
                    $u=$used->get($row->id);$r=$reserved->get($row->id);
                    return ['id'=>(int)$row->id,'name'=>$row->name,'specialty'=>$row->specialty,'published'=>(bool)$row->published,
                        'files'=>(int)($u->files??0),'bytes'=>(int)($u->bytes??0),
                        'reserved_files'=>(int)($r->files??0),'reserved_bytes'=>(int)($r->bytes??0)];
                });
            }
        } catch (\Throwable $e) {
            report($e);$database=false;$tables=[];$counts=[];$profiles=null;$temporary=null;$usage=null;$cloudUsage=null;
        }
        $flags=[];
        foreach(['enabled','community_enabled','community_assets_enabled','creator_profiles_enabled',
            'creator_access_enabled','creator_uploads_enabled','creator_cloud_enabled','customer_inbox_enabled','customer_attachments_enabled','customer_deliveries_enabled'] as $flag)$flags[$flag]=(bool)config('sensaciones.'.$flag);
        $disk=config('filesystems.disks.private_uploads',[]);
        $driver=$disk['driver']??'unknown';
        $endpoint=trim((string)($disk['endpoint']??''));
        $storageConfigured=$driver==='s3'&&!empty($disk['bucket'])&&!empty($disk['key'])&&!empty($disk['secret'])&&$endpoint!=='';
        $studioSchemaReady=$database;
        foreach(['sensaciones_media','sensaciones_collections','sensaciones_settings','sensaciones_uploads','sensaciones_import_items'] as $table){
            if(!$studioSchemaReady||!Schema::hasTable($table)){$studioSchemaReady=false;break;}
        }
        $largeUploadsEnabled=(bool)(config('sensaciones.enabled')&&$studioSchemaReady&&config('sensaciones.direct_uploads')&&$storageConfigured);
        $storage=[
            'driver'=>$driver,
            'configured'=>$storageConfigured,
            'connection_verified'=>false,
            'physical_usage_verified'=>false,
            'module_enabled'=>(bool)config('sensaciones.enabled'),
            'schema_ready'=>$studioSchemaReady,
            'direct_uploads_configured'=>(bool)config('sensaciones.direct_uploads'),
            // Presence indicators only: never return access keys or secret values.
            'configuration'=>[
                'driver_is_s3'=>$driver==='s3',
                'access_key_present'=>filled($disk['key']??null),
                'secret_key_present'=>filled($disk['secret']??null),
                'endpoint_present'=>$endpoint!=='',
                'endpoint_host'=>$endpoint!==''?(parse_url($endpoint,PHP_URL_HOST)?:null):null,
                'region'=>$disk['region']??null,
                'bucket'=>$disk['bucket']??null,
            ],
            'direct_uploads_enabled'=>$largeUploadsEnabled,
            'max_video_bytes'=>$largeUploadsEnabled?262144000:3145728,
            'max_photo_bytes'=>$largeUploadsEnabled?15728640:3145728,
        ];
        return response()->json(['database_available'=>$database,'tables'=>$tables,'flags'=>$flags,
            'counts'=>$counts,'usage'=>$usage,'temporary'=>$temporary,'profiles'=>$profiles,'cloud_usage'=>$cloudUsage,
            'limits'=>['files'=>20,'bytes'=>314572800],
            'storage'=>$storage
        ])->header('Cache-Control','private, no-store');
    }
}
