<?php
namespace Tests\Feature;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NexoraCreatorProfilesTest extends TestCase
{
    protected function setUp(): void {
        parent::setUp();
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite',config('database.default'));
        $this->assertSame(':memory:',config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
        foreach(['2026_11_28_230000_create_nexora_community_proposals.php','2026_11_29_010000_create_nexora_creator_profiles.php'] as $file)
            (require database_path('migrations/'.$file))->up();
        config(['sensaciones.enabled'=>true,'sensaciones.community_enabled'=>true,'sensaciones.creator_profiles_enabled'=>true]);
    }
    public function test_public_profiles_exclude_private_profiles_and_unapproved_works(): void {
        $now=now();
        $proposal=DB::table('nexora_community_proposals')->insertGetId(['author'=>'Autor QA','title'=>'Obra QA','kind'=>'photo',
            'description'=>'Trabajo','contact_email'=>'private@example.com','status'=>'approved','consented_at'=>$now,'created_at'=>$now,'updated_at'=>$now]);
        $profile=DB::table('nexora_creator_profiles')->insertGetId(['anchor_proposal_id'=>$proposal,'name'=>'Autor QA','specialty'=>'photo',
            'bio'=>'Biografía','published'=>false,'authorized_by'=>1,'authorized_at'=>$now,'created_at'=>$now,'updated_at'=>$now]);
        DB::table('nexora_creator_works')->insert(['proposal_id'=>$proposal,'profile_id'=>$profile,'created_at'=>$now,'updated_at'=>$now]);
        $this->getJson('/api/v1/sensaciones/community/creators')->assertJsonCount(0,'data');
        $this->getJson('/api/v1/sensaciones/community/creators/'.$profile)->assertNotFound();
        DB::table('nexora_creator_profiles')->where('id',$profile)->update(['published'=>true]);
        $this->getJson('/api/v1/sensaciones/community/creators?q=Autor')->assertJsonCount(1,'data')->assertJsonMissingPath('data.0.anchor_proposal_id');
        $this->getJson('/api/v1/sensaciones/community/creators/'.$profile)->assertJsonCount(1,'works.data')
            ->assertJsonMissingPath('works.data.0.contact_email');
        DB::table('nexora_community_proposals')->where('id',$proposal)->update(['status'=>'rejected']);
        $this->getJson('/api/v1/sensaciones/community/creators/'.$profile)->assertJsonCount(0,'works.data');
    }
    public function test_admin_routes_require_authentication_and_public_flag(): void {
        $this->getJson('/api/v1/sensaciones/studio/community/creators')->assertUnauthorized();
        $this->postJson('/api/v1/sensaciones/studio/community/creators',[])->assertUnauthorized();
        config(['sensaciones.creator_profiles_enabled'=>false]);
        $this->getJson('/api/v1/sensaciones/community/creators')->assertNotFound();
    }
}
