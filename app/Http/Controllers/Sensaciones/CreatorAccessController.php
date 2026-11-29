<?php
namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreatorAccessController extends Controller
{
    private const ACCESS='nexora_creator_access';
    private const PROFILES='nexora_creator_profiles';
    private const SUBMISSIONS='nexora_creator_submissions';
    private const PROPOSALS='nexora_community_proposals';

    private function enabled(): void {
        abort_unless(config('sensaciones.enabled') && config('sensaciones.community_enabled')
            && config('sensaciones.creator_profiles_enabled') && config('sensaciones.creator_access_enabled')
            && Schema::hasTable(self::ACCESS) && Schema::hasTable(self::SUBMISSIONS)
            && Schema::hasTable(self::PROFILES) && Schema::hasTable(self::PROPOSALS)
            && Schema::hasTable('nexora_creator_works'),404);
    }

    private function secret(): string { return bin2hex(random_bytes(32)); }

    private function privateJson(array $data,int $status=200) {
        return response()->json($data,$status)->header('Cache-Control','no-store, private');
    }

    public function availability() {
        $this->enabled();
        return $this->privateJson(['available'=>true]);
    }

    public function grant(Request $request,int $id) {
        $this->enabled();
        $request->validate(['authorization'=>'accepted']);
        $code=$this->secret();
        $expiry=now()->addHours(24);
        DB::transaction(function()use($request,$id,$code,$expiry){
            $profile=DB::table(self::PROFILES)->where('id',$id)->lockForUpdate()->first();
            abort_unless($profile,404);
            $anchor=DB::table(self::PROPOSALS)->find($profile->anchor_proposal_id);
            abort_unless($anchor&&$anchor->status==='approved',422,'Verifica primero la propuesta inicial del autor.');
            DB::table(self::ACCESS)->upsert([[
                'profile_id'=>$id,'invite_hash'=>hash('sha256',$code),'invite_expires_at'=>$expiry,
                'session_hash'=>null,'session_expires_at'=>null,'granted_by'=>$request->user()->getAuthIdentifier(),
                'created_at'=>now(),'updated_at'=>now(),
            ]],['profile_id'],['invite_hash','invite_expires_at','session_hash','session_expires_at','granted_by','updated_at']);
        });
        return $this->privateJson(['code'=>$code,'expires_at'=>$expiry->toIso8601String()],201);
    }

    public function revoke(int $id) {
        $this->enabled();
        DB::transaction(function()use($id){
            abort_unless(DB::table(self::PROFILES)->where('id',$id)->lockForUpdate()->first(),404);
            DB::table(self::ACCESS)->where('profile_id',$id)->delete();
        });
        return $this->privateJson(['revoked'=>true]);
    }

    public function exchange(Request $request) {
        $this->enabled();
        $data=$request->validate(['code'=>'required|string|regex:/^[a-f0-9]{64}$/D']);
        $session=$this->secret();
        $expiry=now()->addHours(8);
        DB::transaction(function()use($data,$session,$expiry){
            $row=DB::table(self::ACCESS)->where('invite_hash',hash('sha256',$data['code']))
                ->where('invite_expires_at','>',now())->lockForUpdate()->first();
            abort_unless($row,401,'Invitación inválida, vencida o utilizada.');
            $changed=DB::table(self::ACCESS)->where('profile_id',$row->profile_id)
                ->where('invite_hash',hash('sha256',$data['code']))->where('invite_expires_at','>',now())
                ->update(['invite_hash'=>null,'invite_expires_at'=>null,
                    'session_hash'=>hash('sha256',$session),'session_expires_at'=>$expiry,'updated_at'=>now()]);
            abort_unless($changed===1,401,'Invitación inválida, vencida o utilizada.');
        });
        return $this->privateJson(['token'=>$session,'expires_at'=>$expiry->toIso8601String()]);
    }

    public function access(Request $request,bool $lock=false) {
        $this->enabled();
        $token=$request->header('X-Nexora-Creator-Token');
        abort_unless(is_string($token)&&preg_match('/^[a-f0-9]{64}$/D',$token),401,'Acceso de creador requerido.');
        $query=DB::table(self::ACCESS)->where('session_hash',hash('sha256',$token))->where('session_expires_at','>',now());
        if($lock)$query->lockForUpdate();
        $row=$query->first();
        abort_unless($row,401,'Acceso de creador vencido o revocado.');
        $profile=DB::table(self::PROFILES)->find($row->profile_id);
        abort_unless($profile,401);
        return $profile;
    }

    public function dashboard(Request $request) {
        $profile=$this->access($request);
        $ids=DB::table(self::SUBMISSIONS)->where('profile_id',$profile->id)->pluck('proposal_id');
        $works=DB::table('nexora_creator_works')->where('profile_id',$profile->id)->pluck('proposal_id');
        $page=DB::table(self::PROPOSALS)->whereIn('id',$ids->merge($works)->unique()->values())
            ->select('id','title','kind','description','status','created_at')
            ->orderByDesc('id')->paginate(12);
        $uploads=CreatorUploadController::available();
        if($uploads){
            $staged=CreatorUploadController::forProposals($page->getCollection()->pluck('id'));
            $owned=DB::table(self::SUBMISSIONS)->where('profile_id',$profile->id)->whereIn('proposal_id',$page->getCollection()->pluck('id'))->pluck('proposal_id')->map(fn($id)=>(int)$id)->all();
            $attached=DB::table('nexora_community_assets')->whereIn('proposal_id',$page->getCollection()->pluck('id'))->pluck('proposal_id')->map(fn($id)=>(int)$id)->all();
            $page->through(function($row)use($staged,$owned,$attached){
                $row->upload=CreatorUploadController::present($staged->get($row->id));
                $row->can_upload=$row->status==='pending'&&in_array((int)$row->id,$owned,true)&&!$row->upload&&!in_array((int)$row->id,$attached,true);
                return $row;
            });
        }
        return $this->privateJson(['uploads_enabled'=>$uploads,'cloud'=>CreatorCloudController::limits(),'profile'=>['id'=>(int)$profile->id,'name'=>$profile->name,
            'specialty'=>$profile->specialty,'published'=>(bool)$profile->published],'proposals'=>$page]);
    }

    public function submit(Request $request) {
        $this->access($request);
        $data=$request->validate([
            'title'=>'required|string|max:120','kind'=>'required|in:photo,video,design',
            'description'=>'required|string|max:600','rights'=>'accepted','review'=>'accepted','consent'=>'accepted',
        ]);
        $id=DB::transaction(function()use($request,$data){
            $profile=$this->access($request,true);
            $anchor=DB::table(self::PROPOSALS)->find($profile->anchor_proposal_id);
            abort_unless($anchor,409,'El estudio debe revisar tu perfil.');
            $now=now();
            $id=DB::table(self::PROPOSALS)->insertGetId([
                'author'=>$profile->name,'title'=>trim($data['title']),'kind'=>$data['kind'],
                'description'=>trim($data['description']),'contact_email'=>$anchor->contact_email,
                'status'=>'pending','consented_at'=>$now,'created_at'=>$now,'updated_at'=>$now,
            ]);
            DB::table(self::SUBMISSIONS)->insert(['proposal_id'=>$id,'profile_id'=>$profile->id,'created_at'=>$now,'updated_at'=>$now]);
            return $id;
        });
        return $this->privateJson(['id'=>$id,'status'=>'pending'],201);
    }

    public function logout(Request $request) {
        $this->enabled();
        $token=$request->header('X-Nexora-Creator-Token');
        if(is_string($token)&&preg_match('/^[a-f0-9]{64}$/D',$token)){
            DB::table(self::ACCESS)->where('session_hash',hash('sha256',$token))
                ->update(['session_hash'=>null,'session_expires_at'=>null,'updated_at'=>now()]);
        }
        return $this->privateJson(['logged_out'=>true]);
    }
}
