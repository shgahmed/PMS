<?php

namespace Tests\Feature\Rental;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Models\Building;
use Modules\Core\Models\Organization;
use Modules\Rental\Database\Seeders\RentalDatabaseSeeder;
use Modules\Rental\Models\Floor;
use Modules\Rental\Models\Tenant;
use Modules\Rental\Models\Unit;
use Tests\TestCase;

class ImportTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    private User $caretaker;

    private Building $b1;

    private Building $b2;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(CoreDatabaseSeeder::class);
        $this->seed(RentalDatabaseSeeder::class);

        $this->owner = tap(User::factory()->create(), fn ($u) => $u->assignRole('owner'));
        $this->b1 = $this->building('B1');
        $this->b2 = $this->building('B2');
        $this->manager = tap(User::factory()->create(), fn ($u) => $u->assignRole('building_manager'));
        $this->manager->buildings()->attach($this->b1->id);
        $this->caretaker = tap(User::factory()->create(), fn ($u) => $u->assignRole('caretaker'));
        $this->caretaker->buildings()->attach($this->b1->id);
    }

    private function building(string $code): Building
    {
        return Building::create([
            'org_id' => Organization::current()->id, 'code' => $code, 'name' => $code,
            'type' => 'residential', 'ownership_type' => 'own', 'lifecycle_status' => 'operational',
        ]);
    }

    private function csv(string $content, string $name = 'import.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    /** upload, follow to the preview, return [token, preview] */
    private function preview(User $by, string $type, string $content): array
    {
        $r = $this->actingAs($by)->post(route('rental.import.preview', $type), ['file' => $this->csv($content)]);
        $r->assertRedirect();
        parse_str(parse_url($r->headers->get('Location'), PHP_URL_QUERY), $q);

        $page = $this->actingAs($by)->get(route('rental.import.show', ['type' => $type, 'token' => $q['token']]))->assertOk()->viewData('page')['props'];

        return [$q['token'], $page['preview']];
    }

    private const UNIT_HEAD = "building_code,floor,unit_no,type,base_rent,service_charge,status\n";

    public function test_the_template_has_the_columns_and_an_example(): void
    {
        $r = $this->actingAs($this->owner)->get(route('rental.import.template', 'units'))->assertOk();
        $body = $r->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);
        $this->assertStringContainsString('building_code,floor,unit_no', $body);
        $this->assertStringContainsString('B1', $body);   // a real building code of the user

        $this->assertStringContainsString('name,phone', $this->actingAs($this->owner)->get(route('rental.import.template', 'tenants'))->streamedContent());
    }

    public function test_units_are_checked_row_by_row_before_anything_is_saved(): void
    {
        Unit::create(['building_id' => $this->b1->id, 'floor_id' => Floor::create(['building_id' => $this->b1->id, 'level_no' => 1, 'name' => '1st'])->id, 'unit_no' => '1A', 'status' => 'vacant']);

        [, $p] = $this->preview($this->owner, 'units', self::UNIT_HEAD
            ."B1,1,1B,flat,15000,1500,vacant\n"        // good
            ."B1,1,1A,flat,15000,0,vacant\n"           // exists
            ."B1,2,2A,flat,15000,0,vacant\n"           // good
            ."B1,2,2A,flat,15000,0,vacant\n"           // repeated in the file
            ."NOPE,1,9A,flat,100,0,vacant\n"           // unknown building
            ."B1,1,1C,castle,100,0,vacant\n"           // bad type
            ."B1,1,1D,flat,abc,0,vacant\n"             // bad rent
            ."B1,1,1E,flat,100,0,occupied\n"           // occupied comes from a lease
            ."B1,roof top,1F,flat,100,0,vacant\n");     // floor not understood

        $this->assertSame(2, $p['ok']);
        $this->assertSame(7, $p['bad']);
        $by = collect($p['rows'])->keyBy('line');
        $this->assertSame([], $by[2]['errors']);
        $this->assertStringContainsString('already exists', $by[3]['errors'][0]);
        $this->assertStringContainsString('repeated in the file', $by[5]['errors'][0]);
        $this->assertStringContainsString('No building with code', $by[6]['errors'][0]);
        $this->assertNotEmpty($by[7]['errors']);
        $this->assertNotEmpty($by[8]['errors']);
        $this->assertNotEmpty($by[9]['errors']);
        $this->assertStringContainsString('not understood', $by[10]['errors'][0]);
        $this->assertSame(1, Unit::count());   // nothing saved by the preview
    }

    public function test_commit_creates_the_good_rows_and_the_missing_floors(): void
    {
        [$token] = $this->preview($this->owner, 'units', self::UNIT_HEAD
            ."B1,3,3A,flat,15000,1500,vacant\n"
            ."B1,G,G1,shop,40000,0,reserved\n"
            ."B2,B1,P1,parking,3000,0,vacant\n"
            ."B2,3,3A,flat,abc,0,vacant\n");

        $r = $this->actingAs($this->owner)->post(route('rental.import.commit', 'units'), ['token' => $token]);
        $r->assertRedirect(route('rental.import.show', 'units'))->assertSessionHas('success');
        $this->assertStringContainsString('3 imported, 1 skipped, 3 floor(s) added', session('success'));

        $u = Unit::where('unit_no', '3A')->where('building_id', $this->b1->id)->firstOrFail();
        $this->assertSame('15000.00', (string) $u->base_rent);
        $this->assertSame('1500.00', (string) $u->service_charge);
        $this->assertSame(3, Floor::find($u->floor_id)->level_no);
        $this->assertSame('3rd', Floor::find($u->floor_id)->name);
        $this->assertSame('shop', Unit::where('unit_no', 'G1')->value('type'));
        $this->assertSame('reserved', Unit::where('unit_no', 'G1')->value('status'));
        $this->assertSame(0, Floor::find(Unit::where('unit_no', 'G1')->value('floor_id'))->level_no);
        $this->assertSame(-1, Floor::find(Unit::where('unit_no', 'P1')->value('floor_id'))->level_no);
        $this->assertSame(0, Unit::where('building_id', $this->b2->id)->where('unit_no', '3A')->count());

        // the file is gone, the same token cannot be used again
        $this->actingAs($this->owner)->post(route('rental.import.commit', 'units'), ['token' => $token])->assertNotFound();
    }

    public function test_it_uses_an_existing_floor_by_name_and_does_not_make_a_second_one(): void
    {
        $f = Floor::create(['building_id' => $this->b1->id, 'level_no' => 5, 'name' => 'Penthouse']);
        [$token] = $this->preview($this->owner, 'units', self::UNIT_HEAD."B1,Penthouse,PH1,flat,50000,0,vacant\nB1,5,PH2,flat,50000,0,vacant\n");

        $this->actingAs($this->owner)->post(route('rental.import.commit', 'units'), ['token' => $token]);

        $this->assertSame([$f->id, $f->id], Unit::orderBy('id')->pluck('floor_id')->all());
        $this->assertSame(1, Floor::where('building_id', $this->b1->id)->count());
    }

    public function test_friendly_files_are_understood(): void
    {
        // semicolons, a BOM, other column names, a comma in the rent, Bangla digits, optional columns left out, a blank line
        $file = "\xEF\xBB\xBF".'Building;Floor No;Unit;Monthly Rent'."\n"
            .'b1;২;2A;"12,500"'."\n"
            ."\n"
            .'B1;2;2B;১৫০০০'."\n";
        [$token, $p] = $this->preview($this->owner, 'units', $file);

        $this->assertSame(2, $p['ok']);
        $this->assertSame([], $p['missing']);
        $this->actingAs($this->owner)->post(route('rental.import.commit', 'units'), ['token' => $token]);

        $this->assertSame(['12500.00', '15000.00'], Unit::orderBy('unit_no')->get()->map(fn ($u) => (string) $u->base_rent)->all());
        $this->assertSame('flat', Unit::first()->type);
        $this->assertSame('vacant', Unit::first()->status);
        $this->assertSame('0.00', (string) Unit::first()->service_charge);
    }

    public function test_a_file_without_a_required_column_is_refused(): void
    {
        [$token, $p] = $this->preview($this->owner, 'units', "building_code,unit_no\nB1,1A\n");

        $this->assertContains('floor', $p['missing']);
        $this->assertContains('base_rent', $p['missing']);
        $this->assertSame(0, $p['ok']);

        $this->actingAs($this->owner)->post(route('rental.import.commit', 'units'), ['token' => $token])->assertSessionHasErrors('file');
        $this->assertSame(0, Unit::count());
    }

    public function test_only_the_buildings_the_user_may_see_can_be_imported_into(): void
    {
        $this->manager->givePermissionTo('rental.units.manage');
        $this->manager->givePermissionTo('rental.units.import');

        [, $p] = $this->preview($this->manager, 'units', self::UNIT_HEAD."B1,1,1A,flat,100,0,vacant\nB2,1,1A,flat,100,0,vacant\n");

        $this->assertSame(1, $p['ok']);
        $this->assertStringContainsString('No building with code', $p['rows'][1]['errors'][0]);
    }

    public function test_tenants_are_imported_and_duplicates_by_phone_are_caught(): void
    {
        Tenant::create(['name' => 'Old', 'phone' => '01712345678', 'type' => 'family']);

        [$token, $p] = $this->preview($this->manager, 'tenants', "Name,Mobile,Type,NID,Email\n"
            ."Karim,01711000001,family,123,k@example.com\n"
            ."Rahim,+8801712345678,family,,\n"                 // same person as Old
            ."Salma,০১৭১১০০০০০২,bachelor,,\n"                   // Bangla digits
            ."Salma Again,01711-000002,family,,\n"             // repeated in the file
            .",01711000003,family,,\n"                         // no name
            ."Bad Type,01711000004,alien,,\n"
            ."Bad Mail,01711000005,family,,not-an-email\n");

        $this->assertSame(2, $p['ok']);
        $this->assertSame(5, $p['bad']);
        $this->assertStringContainsString('already exists', $p['rows'][1]['errors'][0]);
        $this->assertStringContainsString('repeated in the file', $p['rows'][3]['errors'][0]);

        $this->actingAs($this->manager)->post(route('rental.import.commit', 'tenants'), ['token' => $token])->assertSessionHas('success');

        $this->assertSame(3, Tenant::count());
        $k = Tenant::where('name', 'Karim')->firstOrFail();
        $this->assertSame('pending', $k->police_verification_status);
        $this->assertFalse((bool) $k->blacklisted);
        $this->assertSame('123', $k->nid);
        $this->assertNull(Tenant::where('name', 'Salma')->firstOrFail()->nid);
        $this->assertSame('01711000002', Tenant::where('name', 'Salma')->value('phone'));
    }

    public function test_permissions_and_tokens(): void
    {
        // a caretaker may not import; a manager may import tenants but not units
        $this->actingAs($this->caretaker)->get(route('rental.import.show', 'tenants'))->assertForbidden();
        $this->actingAs($this->manager)->get(route('rental.import.show', 'units'))->assertForbidden();
        $this->actingAs($this->manager)->get(route('rental.import.show', 'tenants'))->assertOk();
        $this->actingAs($this->owner)->get(route('rental.import.show', 'rooms'))->assertNotFound();

        // somebody else's upload cannot be opened or committed
        [$token] = $this->preview($this->owner, 'tenants', "name,phone\nA,01711111111\n");
        $this->actingAs($this->manager)->get(route('rental.import.show', ['type' => 'tenants', 'token' => $token]))->assertNotFound();
        $this->actingAs($this->manager)->post(route('rental.import.commit', 'tenants'), ['token' => $token])->assertNotFound();
        $this->actingAs($this->owner)->post(route('rental.import.commit', 'tenants'), ['token' => '../../etc/passwd'])->assertSessionHasErrors('token');
        $this->assertSame(0, Tenant::count());
    }

    public function test_the_upload_must_be_a_csv_file(): void
    {
        $this->actingAs($this->owner)->post(route('rental.import.preview', 'tenants'), [])->assertSessionHasErrors('file');
        $this->actingAs($this->owner)->post(route('rental.import.preview', 'tenants'), ['file' => UploadedFile::fake()->image('x.png')])->assertSessionHasErrors('file');
    }

    public function test_an_old_windows_file_is_read(): void
    {
        $latin = mb_convert_encoding("name,phone\nJos\u{00E9},01711999999\n", 'Windows-1252', 'UTF-8');

        [$token, $p] = $this->preview($this->owner, 'tenants', $latin);
        $this->assertSame(1, $p['ok']);
        $this->actingAs($this->owner)->post(route('rental.import.commit', 'tenants'), ['token' => $token]);

        $this->assertSame("Jos\u{00E9}", Tenant::firstOrFail()->name);
    }
}
