<?php
namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CustomerDeliveryController extends Controller
{
    private const TABLE='nexora_customer_deliveries';
    public const MAX_BYTES=20971520;
    private const CUSTOMER_QUOTA=104857600;
    private const CUSTOMER_COUNT=10;
    private const GLOBAL_QUOTA=262144000;
    private const GLOBAL_COUNT=100;
    private const TYPES=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','video/mp4'=>'mp4','video/webm'=>'webm','application/pdf'=>'pdf','audio/mpeg'=>'mp3','audio/wav'=>'wav','audio/x-wav'=>'wav','audio/vnd.wave'=>'wav'];
    public static function available(): bool {
        return config('sensaciones.enabled')&&config('sensaciones.customer_inbox_enabled')
            &&config('sensaciones.customer_deliveries_enabled')&&Schema::hasTable(self::TABLE)
            &&Schema::hasTable('nexora_delivery_quota_lock')&&Schema::hasTable('nexora_customers')&&Schema::hasTable('nexora_customer_threads')
            &&(!app()->isProduction()||config('filesystems.disks.private_uploads.driver')==='s3');
    }
    private function json(array $data,int $status=200) {
        return response()->json($data,$status)->header('Cache-Control','private, no-store');
    }
    private static function view($row): array {
        return ['id'=>(int)$row->id,'title'=>$row->title,'name'=>$row->name,'mime'=>$row->mime,'bytes'=>(int)$row->bytes,
            'status'=>$row->status,'feedback'=>$row->feedback,'created_at'=>$row->created_at,'published_at'=>$row->published_at,'reviewed_at'=>$row->reviewed_at];
    }
    public static function metadata(int $threadId,bool $admin=false): array {
        if(!self::available())return [];
        $q=DB::table(self::TABLE)->where('thread_id',$threadId);
        if(!$admin)$q->whereIn('status',['ready','approved','revision']);
        return $q->orderByDesc('id')->get()->map(fn($row)=>self::view($row))->all();
    }
    public function store(Request $request,int $id) {
        abort_unless(self::available(),404);
        $thread=DB::table('nexora_customer_threads')->find($id);abort_unless($thread,404);
        $data=$request->validate(['title'=>'required|string|max:120','file'=>'required|file|max:'.(self::MAX_BYTES/1024),'request_id'=>'required|uuid','rights'=>'accepted']);
        $file=$request->file('file');$mime=$file->getMimeType();$bytes=$file->getSize();
        abort_unless(isset(self::TYPES[$mime])&&$bytes>0&&$bytes<=self::MAX_BYTES,422,'Formato o tamaño no admitido.');
        $name=mb_substr(preg_replace('/[\x00-\x1f\x7f\/\\\\]+/u','_', $file->getClientOriginalName())?:'entrega',0,170);
        $name=(mb_substr(pathinfo($name,PATHINFO_FILENAME),0,160)?:'entrega').'.'.self::TYPES[$mime];
        $disk=Storage::disk('private_uploads');$path=null;
        try {
            $row=DB::transaction(function()use($request,$thread,$id,$data,$file,$mime,$bytes,$name,$disk,&$path){
                // Serialize all new delivery reservations across customer accounts.
                abort_unless(DB::table('nexora_delivery_quota_lock')->where('id',1)->lockForUpdate()->first(),503,'Control de cuota no disponible.');
                $owner=DB::table('nexora_customers')->where('id',$thread->customer_id)->lockForUpdate()->first();
                $current=DB::table('nexora_customer_threads')->where('id',$id)->where('customer_id',$thread->customer_id)->lockForUpdate()->first();
                abort_unless($owner&&$current,404);
                abort_unless($owner->status==='approved',403,'La cuenta debe estar aprobada.');
                $existing=DB::table(self::TABLE)->where('request_id',$data['request_id'])->first();
                if($existing){abort_unless((int)$existing->thread_id===$id,409);return $existing;}
                abort_unless($current->status==='open',409,'La solicitud está cerrada.');
                abort_if(DB::table(self::TABLE)->count()>=self::GLOBAL_COUNT||(int)DB::table(self::TABLE)->sum('bytes')+$bytes>self::GLOBAL_QUOTA,409,'Límite global de entregas alcanzado. Contacta al estudio.');
                $quota=DB::table(self::TABLE)->where('customer_id',$owner->id);
                abort_if($quota->count()>=self::CUSTOMER_COUNT||(int)$quota->sum('bytes')+$bytes>self::CUSTOMER_QUOTA,409,'Cuota de entregas alcanzada.');
                $path=$disk->putFileAs('nexora/customer-deliveries',$file,Str::uuid().'.'.self::TYPES[$mime]);
                abort_unless($path,503,'No se pudo guardar la entrega.');
                $new=DB::table(self::TABLE)->insertGetId(['thread_id'=>$id,'customer_id'=>$owner->id,'request_id'=>$data['request_id'],
                    'title'=>trim($data['title']),'name'=>$name,'mime'=>$mime,'path'=>$path,'bytes'=>$bytes,'status'=>'draft',
                    'admin_id'=>$request->user()->getAuthIdentifier(),'created_at'=>now(),'updated_at'=>now()]);
                return DB::table(self::TABLE)->find($new);
            });
        }catch(\Throwable $e){if($path){try{$disk->delete($path);}catch(\Throwable $cleanup){report($cleanup);}}throw $e;}
        return $this->json(self::view($row),201);
    }
    public function change(Request $request,int $id) {
        abort_unless(self::available(),404);
        $d=$request->validate(['status'=>'required|in:ready,withdrawn','expected_status'=>'required|in:draft,ready,approved,revision']);
        DB::transaction(function()use($id,$d){
            $row=DB::table(self::TABLE)->find($id);abort_unless($row,404);
            $owner=DB::table('nexora_customers')->where('id',$row->customer_id)->lockForUpdate()->first();
            $thread=DB::table('nexora_customer_threads')->where('id',$row->thread_id)->where('customer_id',$row->customer_id)->lockForUpdate()->first();
            $row=DB::table(self::TABLE)->where('id',$id)->lockForUpdate()->first();
            abort_unless($owner&&$thread&&$row&&$row->status===$d['expected_status'],409,'La entrega cambió.');
            if($d['status']==='ready'){
                abort_unless($row->status==='draft'&&$owner->status==='approved'&&$thread->status==='open',409,'No se puede publicar esta entrega.');
                abort_unless(Storage::disk('private_uploads')->exists($row->path),503,'Archivo no disponible.');
            }
            $values=['status'=>$d['status'],'updated_at'=>now()];
            if($d['status']==='ready')$values['published_at']=now();
            DB::table(self::TABLE)->where('id',$id)->update($values);
        });
        return $this->json(['status'=>$d['status']]);
    }
    public function review(Request $request,int $id) {
        abort_unless(self::available(),404);
        $auth=app(CustomerInboxController::class);$auth->customer($request);
        $d=$request->validate(['status'=>'required|in:approved,revision','feedback'=>'required_if:status,revision|nullable|string|max:1000']);
        DB::transaction(function()use($auth,$request,$id,$d){
            $owner=$auth->customer($request,true);
            abort_unless($owner->status==='approved',403);
            $row=DB::table(self::TABLE)->where('customer_id',$owner->id)->whereIn('status',['ready','approved','revision'])->where('id',$id)->lockForUpdate()->first();
            abort_unless($row,404);
            abort_unless($row->status==='ready',409,'Esta versión ya fue revisada.');
            $feedback=trim($d['feedback']??'');
            abort_if($d['status']==='revision'&&$feedback==='',422,'Describe la corrección.');
            DB::table(self::TABLE)->where('id',$id)->update(['status'=>$d['status'],'feedback'=>$feedback?:null,'reviewed_at'=>now(),'updated_at'=>now()]);
        });
        return $this->json(['status'=>$d['status']]);
    }
    private function download($row){
        abort_unless($row,404);$disk=Storage::disk('private_uploads');
        abort_unless($disk->exists($row->path),404);
        return $disk->download($row->path,'nexora-entrega-'.$row->id.'.'.(self::TYPES[$row->mime]??'bin'),[
            'Content-Type'=>'application/octet-stream','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }
    public function customerFile(Request $request,int $id){
        abort_unless(self::available(),404);$owner=app(CustomerInboxController::class)->customer($request);
        abort_unless($owner->status==='approved',403);
        return $this->download(DB::table(self::TABLE)->where('customer_id',$owner->id)->whereIn('status',['ready','approved','revision'])->find($id));
    }
    public function adminFile(int $id){
        abort_unless(self::available(),404);return $this->download(DB::table(self::TABLE)->find($id));
    }
}
