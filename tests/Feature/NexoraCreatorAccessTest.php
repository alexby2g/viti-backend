<?php
namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NexoraCreatorAccessTest extends TestCase
{
    protected function setUp(): void {
        parent::setUp();
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite',config('database.default'));
        $this->assertSame(':memory:',config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
        foreach(['2026_11_28_230000_create_nexora_community_proposals.php','2026_11_29_010000_create_nexora_creator_profiles.php','2026_11_29_020000_create_nexora_creator_access.php'] as $file)
            (require database_path('migrations/'.$file))->up();
        config(['sensaciones.enabled'=>true,'sensaciones.community_enabled'=>true,'sensaciones.creator_profiles_enabled'=>true,'sensaciones.creator_access_enabled'=>true]);
    }

    private function profile(string $name): int {
        $now=now();
        $p=DB::table('nexora_community_proposals')->insertGetId(['author'=>$name,'title'=>'Inicial','kind'=>'photo','description'=>'Trabajo',
            'contact_email'=>strtolower($name).'@example.com','status'=>'approved','consented_at'=>$now,'created_at'=>$now,'updated_at'=>$now]);
        return DB::table('nexora_creator_profiles')->insertGetId(['anchor_proposal_id'=>$p,'name'=>$name,'specialty'=>'photo',
            'published'=>false,'authorized_by'=>1,'authorized_at'=>$now,'created_at'=>$now,'updated_at'=>$now]);
    }

    public function test_invitation_can_be_used_once_and_session_is_scoped(): void {
        $a=$this->profile('AutorA');$b=$this->profile('AutorB');$code=str_repeat('a',64);
        DB::table('nexora_creator_access')->insert(['profile_id'=>$a,'invite_hash'=>hash('sha256',$code),'invite_expires_at'=>now()->addHour(),'granted_by'=>1,'created_at'=>now(),'updated_at'=>now()]);
        $token=$this->postJson('/api/v1/sensaciones/creator-access/exchange',['code'=>$code])->assertOk()->json('token');
        $this->postJson('/api/v1/sensaciones/creator-access/exchange',['code'=>$code])->assertUnauthorized();
        $headers=['X-Nexora-Creator-Token'=>$token];
        $id=$this->postJson('/api/v1/sensaciones/creator-access/proposals',[
            'title'=>'Mi foto','kind'=>'photo','description'=>'Autorizada','rights'=>true,'review'=>true,'consent'=>true,'profile_id'=>$b,'status'=>'approved'
        ],$headers)->assertCreated()->assertJsonPath('status','pending')->json('id');
        $this->assertDatabaseHas('nexora_creator_submissions',['profile_id'=>$a,'proposal_id'=>$id]);
        $this->assertDatabaseHas('nexora_community_proposals',['id'=>$id,'author'=>'AutorA','status'=>'pending']);
        $this->getJson('/api/v1/sensaciones/creator-access/dashboard?profile_id='.$b,$headers)->assertOk()
            ->assertJsonPath('profile.id',$a)->assertJsonCount(1,'proposals.data')->assertJsonMissingPath('proposals.data.0.contact_email');
        $this->postJson('/api/v1/sensaciones/creator-access/logout',[],$headers)->assertOk();
        $this->getJson('/api/v1/sensaciones/creator-access/dashboard',$headers)->assertUnauthorized();
    }

    public function test_expired_access_and_admin_routes_are_protected(): void {
        $id=$this->profile('AutorC');$token=str_repeat('b',64);
        DB::table('nexora_creator_access')->insert(['profile_id'=>$id,'session_hash'=>hash('sha256',$token),
            'session_expires_at'=>now()->subMinute(),'granted_by'=>1,'created_at'=>now(),'updated_at'=>now()]);
        $this->getJson('/api/v1/sensaciones/creator-access/dashboard',['X-Nexora-Creator-Token'=>$token])->assertUnauthorized();
        $this->postJson('/api/v1/sensaciones/studio/community/creators/'.$id.'/access',['authorization'=>true])->assertUnauthorized();
        config(['sensaciones.creator_access_enabled'=>false]);
        $this->getJson('/api/v1/sensaciones/creator-access/availability')->assertNotFound();
    }
}
