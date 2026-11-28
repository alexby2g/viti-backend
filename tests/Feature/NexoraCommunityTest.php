<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NexoraCommunityTest extends TestCase
{
    protected function setUp(): void {
        parent::setUp();
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite',config('database.default'));
        $this->assertSame(':memory:',config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
        (require database_path('migrations/2026_11_28_230000_create_nexora_community_proposals.php'))->up();
        config(['sensaciones.enabled'=>true,'sensaciones.community_enabled'=>true]);
    }

    private function proposal(): array {
        return ['author'=>'Creadora QA','title'=>'Producción QA','kind'=>'photo',
            'description'=>'Trabajo autorizado','contact_email'=>'qa@example.com',
            'rights'=>true,'review'=>true,'consent'=>true];
    }

    public function test_disabled_by_default_configuration_can_hide_module(): void {
        config(['sensaciones.community_enabled'=>false]);
        $this->getJson('/api/v1/sensaciones/community')->assertNotFound();
        $this->postJson('/api/v1/sensaciones/community/proposals',$this->proposal())->assertNotFound();
    }

    public function test_proposals_are_private_until_approval_and_never_expose_contact(): void {
        $this->postJson('/api/v1/sensaciones/community/proposals',$this->proposal()+['status'=>'approved'])
            ->assertCreated()->assertExactJson(['status'=>'pending']);
        $this->getJson('/api/v1/sensaciones/community')->assertJsonCount(0,'data');
        $this->assertDatabaseHas('nexora_community_proposals',['status'=>'pending','contact_email'=>'qa@example.com']);
        DB::table('nexora_community_proposals')->update(['status'=>'approved','reviewed_at'=>now()]);
        $this->getJson('/api/v1/sensaciones/community')->assertOk()->assertJsonCount(1,'data')
            ->assertJsonPath('data.0.author','Creadora QA')->assertJsonMissingPath('data.0.contact_email');
        DB::table('nexora_community_proposals')->update(['status'=>'rejected']);
        $this->getJson('/api/v1/sensaciones/community')->assertJsonCount(0,'data');
    }

    public function test_consent_and_rights_are_required(): void {
        $this->postJson('/api/v1/sensaciones/community/proposals',array_replace($this->proposal(),['consent'=>false,'rights'=>false]))
            ->assertUnprocessable()->assertJsonValidationErrors(['consent','rights']);
        $this->assertDatabaseCount('nexora_community_proposals',0);
    }

    public function test_review_requires_authentication(): void {
        $this->getJson('/api/v1/sensaciones/studio/community')->assertUnauthorized();
        $this->patchJson('/api/v1/sensaciones/studio/community/1',['status'=>'approved','expected_status'=>'pending'])->assertUnauthorized();
    }
}
