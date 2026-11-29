<?php
namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreatorProfileController extends Controller
{
    private const PROFILES='nexora_creator_profiles';
    private const WORKS='nexora_creator_works';
    private const PROPOSALS='nexora_community_proposals';

    private function enabled(): void {
        abort_unless(config('sensaciones.enabled') && config('sensaciones.community_enabled')
            && config('sensaciones.creator_profiles_enabled') && Schema::hasTable(self::PROFILES)
            && Schema::hasTable(self::WORKS) && Schema::hasTable(self::PROPOSALS),404);
    }

    private function works(int $id) {
        return DB::table(self::WORKS.' as w')->join(self::PROPOSALS.' as p','p.id','=','w.proposal_id')
            ->where('w.profile_id',$id)->where('p.status','approved');
    }

    private function images(int $id) {
        if(!CommunityAssetController::available())return collect();
        return $this->works($id)->join('nexora_community_assets as a','a.proposal_id','=','p.id')
            ->where('a.visible',true)->where('a.kind','photo')
            ->select('a.id','a.kind','a.visible','p.title')->orderByDesc('a.id')->get();
    }

    private function card($row): array {
        $images=$this->images((int)$row->id)->keyBy('id');
        return ['id'=>(int)$row->id,'name'=>$row->name,'specialty'=>$row->specialty,'bio'=>$row->bio,
            'avatar'=>CommunityAssetController::present($images->get($row->avatar_asset_id)),
            'cover'=>CommunityAssetController::present($images->get($row->cover_asset_id))];
    }

    public function index(Request $request) {
        $this->enabled();
        $data=$request->validate(['q'=>'nullable|string|max:80','specialty'=>'nullable|in:photo,video,design,mixed']);
        $query=DB::table(self::PROFILES)->where('published',true);
        if(!empty($data['q']))$query->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($data['q']).'%']);
        if(!empty($data['specialty']))$query->where('specialty',$data['specialty']);
        return response()->json($query->orderBy('name')->orderBy('id')->paginate(12)->through(fn($p)=>$this->card($p)));
    }

    public function show(int $id) {
        $this->enabled();
        $profile=DB::table(self::PROFILES)->where('published',true)->find($id);
        abort_unless($profile,404);
        $page=$this->works($id)->select('p.id','p.author','p.title','p.kind','p.description')
            ->orderByDesc('p.id')->paginate(12);
        if(CommunityAssetController::available()){
            $assets=DB::table('nexora_community_assets')->whereIn('proposal_id',$page->getCollection()->pluck('id'))
                ->where('visible',true)->get()->keyBy('proposal_id');
            $page->through(function($row)use($assets){
                $row->asset=CommunityAssetController::present($assets->get($row->id));
                return $row;
            });
        }
        return response()->json(['profile'=>$this->card($profile),'works'=>$page]);
    }

    public function studio(Request $request) {
        $this->enabled();
        $data=$request->validate(['q'=>'nullable|string|max:80']);
        $query=DB::table(self::PROFILES);
        if(!empty($data['q']))$query->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($data['q']).'%']);
        return response()->json($query->orderByDesc('id')->paginate(12));
    }

    public function studioShow(int $id) {
        $this->enabled();
        $profile=DB::table(self::PROFILES)->find($id);
        abort_unless($profile,404);
        $works=DB::table(self::WORKS.' as w')->join(self::PROPOSALS.' as p','p.id','=','w.proposal_id')
            ->where('w.profile_id',$id)->select('p.id','p.title','p.author','p.status')->orderByDesc('p.id')->get();
        return response()->json(['profile'=>$profile,'works'=>$works,'images'=>$this->images($id)]);
    }

    private function profileData(Request $request): array {
        $data=$request->validate(['name'=>'required|string|max:80','specialty'=>'required|in:photo,video,design,mixed',
            'bio'=>'nullable|string|max:800','authorization'=>'accepted']);
        return ['name'=>trim($data['name']),'specialty'=>$data['specialty'],'bio'=>trim($data['bio']??''),
            'authorized_by'=>$request->user()->getAuthIdentifier(),'authorized_at'=>now(),'updated_at'=>now()];
    }

    public function create(Request $request) {
        $this->enabled();
        $data=$request->validate(['proposal_id'=>'required|integer|min:1']);
        $values=$this->profileData($request);
        $id=DB::transaction(function()use($data,$values){
            $proposal=DB::table(self::PROPOSALS)->where('id',$data['proposal_id'])->lockForUpdate()->first();
            abort_unless($proposal&&$proposal->status==='approved',422,'La propuesta inicial debe estar aprobada.');
            if(Schema::hasTable('nexora_creator_submissions')){
                abort_if(DB::table('nexora_creator_submissions')->where('proposal_id',$proposal->id)->exists(),409,'El trabajo ya pertenece a un creador registrado. Vincúlalo a su perfil.');
            }
            abort_if(DB::table(self::WORKS)->where('proposal_id',$proposal->id)->exists(),409,'Esta propuesta ya pertenece a un perfil.');
            $id=DB::table(self::PROFILES)->insertGetId($values+['anchor_proposal_id'=>$proposal->id,'published'=>false,'created_at'=>now()]);
            DB::table(self::WORKS)->insert(['proposal_id'=>$proposal->id,'profile_id'=>$id,'created_at'=>now(),'updated_at'=>now()]);
            return $id;
        });
        return response()->json(['id'=>$id,'published'=>false],201);
    }

    public function update(Request $request,int $id) {
        $this->enabled();
        $values=$this->profileData($request);
        $data=$request->validate(['published'=>'required|boolean','avatar_asset_id'=>'nullable|integer|min:1','cover_asset_id'=>'nullable|integer|min:1']);
        DB::transaction(function()use($id,$data,$values){
            $profile=DB::table(self::PROFILES)->where('id',$id)->lockForUpdate()->first();
            abort_unless($profile,404);
            $images=$this->images($id)->pluck('id')->map(fn($x)=>(int)$x)->all();
            foreach(['avatar_asset_id','cover_asset_id'] as $key){
                abort_if(!empty($data[$key])&&!in_array((int)$data[$key],$images,true),422,'Selecciona imágenes autorizadas de este creador.');
            }
            abort_if($data['published']&&!$this->works($id)->exists(),422,'Debe existir al menos una propuesta aprobada.');
            DB::table(self::PROFILES)->where('id',$id)->update($values+['published'=>$data['published'],
                'avatar_asset_id'=>$data['avatar_asset_id']??null,'cover_asset_id'=>$data['cover_asset_id']??null]);
        });
        return response()->json(['id'=>$id,'published'=>(bool)$data['published']]);
    }

    public function link(Request $request,int $id) {
        $this->enabled();
        $data=$request->validate(['proposal_id'=>'required|integer|min:1','authorization'=>'accepted']);
        DB::transaction(function()use($id,$data){
            $profile=DB::table(self::PROFILES)->where('id',$id)->lockForUpdate()->first();
            abort_unless($profile,404);
            $proposal=DB::table(self::PROPOSALS)->where('id',$data['proposal_id'])->lockForUpdate()->first();
            $anchor=DB::table(self::PROPOSALS)->find($profile->anchor_proposal_id);
            abort_unless($proposal&&$anchor&&$proposal->status==='approved',422,'Selecciona una propuesta aprobada.');
            abort_unless(mb_strtolower(trim($proposal->contact_email))===mb_strtolower(trim($anchor->contact_email)),422,'El contacto no coincide con el del perfil.');
            if(Schema::hasTable('nexora_creator_submissions')){
                $owner=DB::table('nexora_creator_submissions')->where('proposal_id',$proposal->id)->value('profile_id');
                abort_if($owner!==null&&(int)$owner!==$id,409,'El trabajo fue enviado desde otro perfil.');
            }
            $existing=DB::table(self::WORKS)->where('proposal_id',$proposal->id)->first();
            abort_if($existing&&(int)$existing->profile_id!==$id,409,'La propuesta pertenece a otro perfil.');
            if(!$existing)DB::table(self::WORKS)->insert(['proposal_id'=>$proposal->id,'profile_id'=>$id,'created_at'=>now(),'updated_at'=>now()]);
        });
        return response()->json(['linked'=>true]);
    }

    public function unlink(int $id,int $proposalId) {
        $this->enabled();
        DB::transaction(function()use($id,$proposalId){
            $profile=DB::table(self::PROFILES)->where('id',$id)->lockForUpdate()->first();
            abort_unless($profile,404);
            abort_if((int)$profile->anchor_proposal_id===$proposalId,409,'La propuesta inicial no se puede desvincular; puedes ocultar el perfil.');
            DB::table(self::WORKS)->where('profile_id',$id)->where('proposal_id',$proposalId)->delete();
            $images=$this->images($id)->pluck('id')->map(fn($x)=>(int)$x)->all();
            $changes=['updated_at'=>now()];
            foreach(['avatar_asset_id','cover_asset_id'] as $key)if(!in_array((int)$profile->$key,$images,true))$changes[$key]=null;
            if(!$this->works($id)->exists())$changes['published']=false;
            DB::table(self::PROFILES)->where('id',$id)->update($changes);
        });
        return response()->json(['linked'=>false]);
    }
}
