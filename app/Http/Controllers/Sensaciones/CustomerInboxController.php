<?php
namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class CustomerInboxController extends Controller
{
    private const C='nexora_customers';
    private const T='nexora_customer_threads';
    private const M='nexora_customer_messages';

    private function enabled(): void {
        abort_unless(config('sensaciones.enabled')&&config('sensaciones.customer_inbox_enabled')
            &&Schema::hasTable(self::C)&&Schema::hasTable(self::T)&&Schema::hasTable(self::M),404);
    }
    private function json(array $data,int $status=200) {
        return response()->json($data,$status)->header('Cache-Control','private, no-store');
    }
    private function phone(string $raw): string {
        $number=preg_replace('/[\s()-]/u','',trim($raw));
        if(preg_match('/^[67][0-9]{7}$/D',$number))$number='+591'.$number;
        if(!preg_match('/^\+[1-9][0-9]{7,14}$/D',$number))
            throw ValidationException::withMessages(['phone'=>'Ingresa un celular boliviano de 8 dígitos o un número internacional con +.']);
        return $number;
    }
    private function publicCustomer($row): array {
        return ['id'=>(int)$row->id,'full_name'=>$row->full_name,'phone'=>$row->phone,'status'=>$row->status];
    }
    public function customer(Request $request,bool $lock=false) {
        $this->enabled();
        $token=$request->header('X-Nexora-Customer-Token');
        abort_unless(is_string($token)&&preg_match('/^[a-f0-9]{64}$/D',$token),401);
        $query=DB::table(self::C)->where('session_hash',hash('sha256',$token))->where('session_expires_at','>',now())
            ->whereIn('status',['pending','approved']);
        if($lock)$query->lockForUpdate();
        $row=$query->first();abort_unless($row,401);return $row;
    }
    public function availability() {
        $this->enabled();return $this->json(['available'=>true,'attachments_enabled'=>CustomerAttachmentController::available(),'attachment_max_bytes'=>CustomerAttachmentController::MAX_BYTES]);
    }
    public function register(Request $request) {
        $this->enabled();
        $d=$request->validate(['full_name'=>'required|string|min:3|max:120','phone'=>'required|string|max:32',
            'password'=>'required|string|min:8|max:72']);
        if(strlen($d['password'])>72)throw ValidationException::withMessages(['password'=>'La contraseña supera el límite permitido.']);
        $phone=$this->phone($d['phone']);
        $hash=Hash::make($d['password']);
        // Unique normalized phone; generic duplicate response without returning account information.
        $inserted=DB::table(self::C)->insertOrIgnore(['full_name'=>trim($d['full_name']),'phone'=>$phone,
            'password_hash'=>$hash,'status'=>'pending','created_at'=>now(),'updated_at'=>now()]);
        abort_unless($inserted===1,409,'No se pudo crear la cuenta. Si ya tienes una, inicia sesión.');
        return $this->json(['status'=>'pending'],201);
    }
    public function login(Request $request) {
        $this->enabled();
        $d=$request->validate(['phone'=>'required|string|max:32','password'=>'required|string|max:72']);
        abort_if(strlen($d['password'])>72,401,'Credenciales inválidas.');
        $phone=$this->phone($d['phone']);
        $row=DB::table(self::C)->where('phone',$phone)->first();
        // The configured Laravel driver is Argon2id. Use a valid dummy hash
        // for absent accounts so invalid credentials never cause an algorithm exception.
        $valid=Hash::check($d['password'],$row?->password_hash??'$argon2id$v=19$m=65536,t=4,p=1$On5fsYp5r8wSSmPZZrvZQg$yOc8EYYd3bwH9f5DegTJMDn1f0Ej5IHDEcl7WKWeeLg');
        abort_unless($row&&$valid&&in_array($row->status,['pending','approved'],true),401,'Credenciales inválidas o acceso no disponible.');
        $token=bin2hex(random_bytes(32));
        $changed=DB::table(self::C)->where('id',$row->id)->whereIn('status',['pending','approved'])->update([
            'session_hash'=>hash('sha256',$token),'session_expires_at'=>now()->addHours(12),'updated_at'=>now()]);
        abort_unless($changed===1,401);
        return $this->json(['token'=>$token]);
    }
    public function logout(Request $request) {
        $row=$this->customer($request);
        DB::table(self::C)->where('id',$row->id)->where('session_hash',$row->session_hash)->update([
            'session_hash'=>null,'session_expires_at'=>null,'updated_at'=>now()]);
        return $this->json(['logged_out'=>true]);
    }
    public function dashboard(Request $request) {
        $row=$this->customer($request);
        $threads=DB::table(self::T)->where('customer_id',$row->id)->orderByDesc('updated_at')->orderByDesc('id')->paginate(20);
        return $this->json(['customer'=>$this->publicCustomer($row),'threads'=>$threads->toArray(),
            'can_request'=>$row->status==='approved'||!DB::table(self::T)->where('customer_id',$row->id)->exists()]);
    }
    public function createThread(Request $request) {
        $this->customer($request);
        $d=$request->validate(['kind'=>'required|in:photo,video,design,other','subject'=>'required|string|max:120','body'=>'required|string|max:2000']);
        $id=DB::transaction(function()use($request,$d){
            $row=$this->customer($request,true);
            $count=DB::table(self::T)->where('customer_id',$row->id)->count();
            abort_if($count>=50||($row->status==='pending'&&$count>0),403,'Espera la aprobación de tu cuenta o contacta al estudio.');
            $now=now();
            $id=DB::table(self::T)->insertGetId(['customer_id'=>$row->id,'kind'=>$d['kind'],'subject'=>trim($d['subject']),
                'status'=>'open','created_at'=>$now,'updated_at'=>$now]);
            DB::table(self::M)->insert(['thread_id'=>$id,'sender'=>'customer','body'=>trim($d['body']),'created_at'=>$now,'updated_at'=>$now]);
            return $id;
        });
        return $this->json(['id'=>$id],201);
    }
    private function detail($thread,bool $admin=false,bool $approved=false): array {
        $messages=DB::table(self::M)->where('thread_id',$thread->id)->select('id','sender','body','created_at')
            ->orderByDesc('id')->paginate(40);
        return ['thread'=>$thread,'messages'=>$messages->toArray(),'attachments_enabled'=>CustomerAttachmentController::available(),'attachment_max_bytes'=>CustomerAttachmentController::MAX_BYTES,'attachments'=>CustomerAttachmentController::metadata((int)$thread->id),'deliveries_enabled'=>CustomerDeliveryController::available()&&($admin||$approved),'delivery_max_bytes'=>CustomerDeliveryController::MAX_BYTES,'deliveries'=>($admin||$approved)?CustomerDeliveryController::metadata((int)$thread->id,$admin):[]];
    }
    public function thread(Request $request,int $id) {
        $row=$this->customer($request);
        $thread=DB::table(self::T)->where('customer_id',$row->id)->find($id);
        abort_unless($thread,404);return $this->json($this->detail($thread,false,$row->status==='approved'));
    }
    private function append($thread,string $sender,string $body,?int $admin=null): void {
        abort_unless($thread->status==='open',409,'La solicitud está cerrada.');
        abort_if(DB::table(self::M)->where('thread_id',$thread->id)->count()>=200,409,'Límite de mensajes de esta solicitud.');
        DB::table(self::M)->insert(['thread_id'=>$thread->id,'sender'=>$sender,'body'=>trim($body),'admin_id'=>$admin,'created_at'=>now(),'updated_at'=>now()]);
        DB::table(self::T)->where('id',$thread->id)->update(['updated_at'=>now()]);
    }
    public function reply(Request $request,int $id) {
        $this->customer($request);$d=$request->validate(['body'=>'required|string|max:2000']);
        DB::transaction(function()use($request,$id,$d){
            $row=$this->customer($request,true);
            $thread=DB::table(self::T)->where('customer_id',$row->id)->where('id',$id)->lockForUpdate()->first();
            abort_unless($thread,404);abort_unless($row->status==='approved',403,'Tu cuenta está pendiente de aprobación.');
            $this->append($thread,'customer',$d['body']);
        });
        return $this->json(['sent'=>true],201);
    }
    // Action-oriented inbox summary, not a read receipt or push notification.
    // All lists are bounded; counts cover the matching scope.
    private function notificationGroup($query,string $order='id'): array {
        return ['total'=>(clone $query)->count(),'items'=>$query->orderByDesc($order)->limit(20)->get()->all()];
    }
    private function latestSender(string $sender,?int $customerId=null) {
        $query=DB::table(self::T.' as t')->join(self::C.' as c','c.id','=','t.customer_id')
            ->join(self::M.' as m','m.thread_id','=','t.id')
            ->where('t.status','open')->whereIn('c.status',['pending','approved'])
            ->where('m.sender',$sender)
            ->whereNotExists(function($q){$q->selectRaw('1')->from(self::M.' as later')->whereColumn('later.thread_id','t.id')->whereColumn('later.id','>','m.id');})
            ->select('t.id as thread_id','t.subject','m.created_at as event_at','m.id as event_id');
        if($customerId!==null)$query->where('t.customer_id',$customerId);
        return $query;
    }
    private function deliveryNotifications(string $status,?int $customerId=null): ?array {
        if(!CustomerDeliveryController::available())return null;
        $query=DB::table('nexora_customer_deliveries as d')->join(self::T.' as t',function($j){$j->on('t.id','=','d.thread_id')->on('t.customer_id','=','d.customer_id');})
            ->join(self::C.' as c','c.id','=','d.customer_id')->where('c.status','approved')->where('d.status',$status)
            ->select('d.id as delivery_id','t.id as thread_id','t.subject','d.title','d.updated_at as event_at');
        if($customerId!==null)$query->where('d.customer_id',$customerId);
        return $this->notificationGroup($query,'d.id');
    }
    public function notifications(Request $request) {
        $owner=$this->customer($request);
        return $this->json(['groups'=>[
            'studio_replies'=>$this->notificationGroup($this->latestSender('studio',(int)$owner->id),'m.id'),
            'reviews_due'=>$owner->status==='approved'?$this->deliveryNotifications('ready',(int)$owner->id):null
        ],'checked_at'=>now()->toIso8601String()]);
    }
    public function adminNotifications() {
        $this->enabled();
        $pending=DB::table(self::C)->where('status','pending')->count();
        return $this->json(['groups'=>[
            'pending_accounts'=>['total'=>$pending,'items'=>[]],
            'awaiting_reply'=>$this->notificationGroup($this->latestSender('customer'),'m.id'),
            'revisions'=>$this->deliveryNotifications('revision'),
            'approved'=>$this->deliveryNotifications('approved')
        ],'checked_at'=>now()->toIso8601String()]);
    }
    public function customers(Request $request) {
        $this->enabled();
        $d=$request->validate(['status'=>'nullable|in:pending,approved,suspended','q'=>'nullable|string|max:120']);
        $query=DB::table(self::C)->select('id','full_name','phone','status','created_at','reviewed_at');
        if(!empty($d['status']))$query->where('status',$d['status']);
        if(!empty($d['q']))$query->where(function($q)use($d){$q->whereRaw('LOWER(full_name) LIKE ?', ['%'.mb_strtolower($d['q']).'%'])->orWhere('phone','like','%'.$d['q'].'%');});
        return $this->json($query->orderByDesc('id')->paginate(20)->toArray());
    }
    public function review(Request $request,int $id) {
        $this->enabled();$d=$request->validate(['status'=>'required|in:approved,suspended','expected_status'=>'required|in:pending,approved,suspended']);
        $values=['status'=>$d['status'],'reviewed_by'=>$request->user()->getAuthIdentifier(),'reviewed_at'=>now(),'updated_at'=>now()];
        if($d['status']==='suspended')$values+=['session_hash'=>null,'session_expires_at'=>null];
        $changed=DB::table(self::C)->where('id',$id)->where('status',$d['expected_status'])->update($values);
        abort_unless($changed,409,'La cuenta cambió. Actualiza la lista.');
        return $this->json(['status'=>$d['status']]);
    }
    public function inbox(Request $request) {
        $this->enabled();$d=$request->validate(['status'=>'nullable|in:open,closed','customer_id'=>'nullable|integer|min:1']);
        $query=DB::table(self::T.' as t')->join(self::C.' as c','c.id','=','t.customer_id')
            ->select('t.id','t.kind','t.subject','t.status','t.updated_at','c.full_name','c.phone','c.status as customer_status');
        if(!empty($d['status']))$query->where('t.status',$d['status']);
        if(!empty($d['customer_id']))$query->where('t.customer_id',$d['customer_id']);
        return $this->json($query->orderByDesc('t.updated_at')->orderByDesc('t.id')->paginate(20)->toArray());
    }
    public function adminThread(int $id) {
        $this->enabled();$thread=DB::table(self::T.' as t')->join(self::C.' as c','c.id','=','t.customer_id')
            ->select('t.*','c.full_name','c.phone','c.status as customer_status')->where('t.id',$id)->first();
        abort_unless($thread,404);return $this->json($this->detail($thread,true));
    }
    public function adminReply(Request $request,int $id) {
        $this->enabled();$d=$request->validate(['body'=>'required|string|max:2000']);
        DB::transaction(function()use($request,$id,$d){
            $thread=DB::table(self::T)->where('id',$id)->lockForUpdate()->first();abort_unless($thread,404);
            $this->append($thread,'studio',$d['body'],(int)$request->user()->getAuthIdentifier());
        });
        return $this->json(['sent'=>true],201);
    }
    public function close(Request $request,int $id) {
        $this->enabled();$d=$request->validate(['status'=>'required|in:open,closed','expected_status'=>'required|in:open,closed']);
        $changed=DB::table(self::T)->where('id',$id)->where('status',$d['expected_status'])->update(['status'=>$d['status'],'updated_at'=>now()]);
        abort_unless($changed,409,'La solicitud cambió. Actualiza la lista.');
        return $this->json(['status'=>$d['status']]);
    }
}
