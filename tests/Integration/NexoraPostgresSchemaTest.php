<?php
namespace Tests\Integration;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NexoraPostgresSchemaTest extends TestCase
{
    public function test_additive_schema_roundtrip_preserves_existing_rows(): void
    {
        if (getenv('NEXORA_SCHEMA_TEST') !== '1' || getenv('GITHUB_ACTIONS') !== 'true') {
            $this->markTestSkipped('Only the disposable GitHub Actions PostgreSQL service may run this test.');
        }
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('127.0.0.1', config('database.connections.pgsql.host'));
        $this->assertSame('nexora_ci_ephemeral', config('database.connections.pgsql.database'));
        $this->assertSame('nexora_ci', config('database.connections.pgsql.username'));
        $this->assertEmpty(config('database.connections.pgsql.url'));
        $this->assertSame('nexora_ci_ephemeral', DB::selectOne('select current_database() as db')->db);
        $this->assertSame('nexora_ci', DB::selectOne('select current_user as usr')->usr);
        $this->assertSame([], DB::select("select tablename from pg_tables where schemaname = 'public'"), 'Expected an empty disposable database before any schema changes.');

        $files=glob(database_path('migrations/*create_nexora_*.php'));
        sort($files);
        $this->assertCount(10,$files);
        $tables=['nexora_community_proposals','nexora_community_assets','nexora_creator_profiles',
            'nexora_creator_works','nexora_creator_access','nexora_creator_submissions',
            'nexora_creator_uploads','nexora_creator_cloud_tickets','nexora_customers','nexora_customer_threads','nexora_customer_messages','nexora_customer_attachments','nexora_customer_deliveries','nexora_delivery_quota_lock'];

        DB::transaction(function()use($files,$tables){
            Schema::create('viti_ci_existing_record',function(Blueprint $table){
                $table->id();
                $table->string('label');
            });
            DB::table('viti_ci_existing_record')->insert(['id'=>1,'label'=>'preserve-me']);
            $migrations=array_map(fn($file)=>require $file,$files);
            foreach($migrations as $migration)$migration->up();
            Schema::create('sensaciones_media',function(Blueprint $table){
                $table->id();
                $table->unsignedBigInteger('usuario_id');
                $table->string('title',150);
                $table->text('description')->nullable();
                $table->string('kind',16);
                $table->string('path');
                $table->string('mime',100);
                $table->boolean('published')->default(false);
                $table->timestamps();
            });
            DB::table('sensaciones_media')->insert(['id'=>1,'usuario_id'=>1,'title'=>'Keep media','kind'=>'photo','path'=>'sensaciones/media/keep.jpg','mime'=>'image/jpeg','published'=>false,'created_at'=>now(),'updated_at'=>now()]);
            $trashMigration=require database_path('migrations/2026_12_02_000001_add_nexora_media_trash_columns.php');
            $trashMigration->up();
            $this->assertTrue(Schema::hasColumn('sensaciones_media','deleted_at'));
            $this->assertTrue(Schema::hasColumn('sensaciones_media','deleted_by'));
            $this->assertDatabaseHas('sensaciones_media',['id'=>1,'title'=>'Keep media','deleted_at'=>null]);
            $trashMigration->down();
            $this->assertFalse(Schema::hasColumn('sensaciones_media','deleted_at'));
            $this->assertDatabaseHas('sensaciones_media',['id'=>1,'title'=>'Keep media']);
            Schema::drop('sensaciones_media');

            foreach($tables as $table)$this->assertTrue(Schema::hasTable($table),$table);
            $now=now();
            $id=DB::table('nexora_community_proposals')->insertGetId([
                'author'=>'QA','title'=>'Fixture','kind'=>'photo','contact_email'=>'qa@example.test',
                'description'=>'Test','consented_at'=>$now,'created_at'=>$now,'updated_at'=>$now,
            ]);
            $this->assertDatabaseHas('nexora_community_proposals',['id'=>$id,'status'=>'pending']);
            $this->assertDatabaseHas('viti_ci_existing_record',['id'=>1,'label'=>'preserve-me']);
            foreach(array_reverse($migrations) as $migration)$migration->down();
            foreach($tables as $table)$this->assertFalse(Schema::hasTable($table),$table);
            $this->assertDatabaseHas('viti_ci_existing_record',['id'=>1,'label'=>'preserve-me']);
            // This fixture exists only in the disposable CI database.
            Schema::create('usuarios',function(Blueprint $table){$table->id();$table->string('usuario');});
            DB::table('usuarios')->insert(['id'=>1,'usuario'=>'keep-admin']);
            $factorMigration=require database_path('migrations/2026_12_02_000002_create_admin_two_factor.php');
            $factorMigration->up();
            $this->assertTrue(Schema::hasTable('nexora_admin_two_factor'));
            $this->assertDatabaseHas('usuarios',['id'=>1,'usuario'=>'keep-admin']);
            $factorMigration->down();
            $this->assertFalse(Schema::hasTable('nexora_admin_two_factor'));
            $this->assertDatabaseHas('usuarios',['id'=>1,'usuario'=>'keep-admin']);
            $preferencesMigration=require database_path('migrations/2026_12_02_000003_add_nexora_admin_preferences.php');
            $preferencesMigration->up();
            $this->assertTrue(Schema::hasTable('nexora_admin_preferences'));
            $this->assertDatabaseHas('usuarios',['id'=>1,'usuario'=>'keep-admin']);
            $preferencesMigration->down();
            $this->assertFalse(Schema::hasTable('nexora_admin_preferences'));
            $this->assertDatabaseHas('usuarios',['id'=>1,'usuario'=>'keep-admin']);
            Schema::drop('usuarios');
            Schema::drop('viti_ci_existing_record');
        });
    }
}
