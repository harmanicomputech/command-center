<?php

namespace Tests\Feature;

use App\Models\PollingUnit;
use App\Models\User;
use App\Models\Voter;
use App\Models\Ward;
use App\Services\Points;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\LoadsRegister;
use Tests\TestCase;

/**
 * PU canvass lists: people from the campaign's polling unit lists, filed
 * under their real ward and polling unit, labelled "PU canvass".
 */
class PuCanvassImportTest extends TestCase
{
    use LoadsRegister;
    use RefreshDatabase;

    private const HEADER = "lga,lga_code,ward,ward_code,pu,pu_code,name,phone\n";

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadSmallRegister();
        $this->admin = User::factory()->admin()->create();
    }

    private function import(string $rows, ?User $by = null)
    {
        return $this->actingAs($by ?? $this->admin)->post(route('voters.pu-canvass.import'), [
            'file' => UploadedFile::fake()->createWithContent('pu.csv', self::HEADER.$rows),
        ]);
    }

    private function sample(): string
    {
        return "IZZI,10,AGBAJA WARD,01,OPEN SPACE AT EKE MARKET,001,ADA   NWEKE,8000001234\n"
            ."Izzi,10,Agbaja Ward,01,Open Space At Eke Market,001,Obi Eze,\n"
            ."Izzi,10,Agbaja Ward,01,Community School Ndiagu,004,Chika Obi,12345\n"
            ."Izzi,10,Ishieke Ward,07,Ishieke Hall,002,Uche Ali,08000005678\n"
            ."Izzi,10,,07,Ishieke Hall,002,No Ward Here,08000009999\n";
    }

    public function test_people_are_filed_under_their_real_ward_and_polling_unit(): void
    {
        $this->import($this->sample())->assertRedirect(route('voters.pu-canvass'))
            ->assertSessionHas('imported', fn ($result) => $result['voters'] === 4 && $result['wards_named'] === 1 && $result['wards_added'] === 1
                && $result['units_named'] === 1 && $result['units_added'] === 2 && $result['no_phone'] === 1 && $result['bad_phone'] === 1 && $result['skipped_total'] === 1);

        // The register's "Izzi Ward 01" takes its real name; its PU 001 too.
        $ward = Ward::query()->where('register_name', 'Izzi Ward 01')->first();
        $this->assertSame(['Agbaja Ward', '10-01'], [$ward->name, $ward->inec_code]);
        $unit = PollingUnit::query()->where('inec_code', '10-01-001')->first();
        $this->assertSame([$ward->id, 'Open Space At Eke Market'], [$unit->ward_id, $unit->name]);
        $this->assertSame(2, PollingUnit::query()->where('ward_id', $ward->id)->count(), 'PU 004 is added.');

        // Ward 07 isn't in the register: added.
        $added = Ward::query()->where('inec_code', '10-07')->first();
        $this->assertSame(['Ishieke Ward', 'Izzi'], [$added->name, $added->lga->name]);

        $ada = Voter::query()->where('name', 'Ada Nweke')->first();
        $this->assertSame(['pu_canvass', null, null, $unit->id, '+2348000001234'], [$ada->source, $ada->support_level, $ada->captured_by, $ada->polling_unit_id, $ada->phone]);
        $this->assertNull(Voter::query()->where('name', 'Obi Eze')->value('phone_hash'));
        $this->assertSame('Phone in the PU list: 12345', Voter::query()->where('name', 'Chika Obi')->value('notes'));
    }

    public function test_importing_the_same_list_again_adds_no_one_twice(): void
    {
        $this->import($this->sample());
        $this->import($this->sample())->assertSessionHas('imported', fn ($result) => $result['voters'] === 0 && $result['already'] === 4 && $result['wards_added'] === 0 && $result['units_added'] === 0);

        $this->assertSame(4, Voter::query()->count());
        $this->assertSame(1, Ward::query()->where('inec_code', '10-07')->count());
    }

    public function test_they_earn_no_points_and_stay_out_of_support_shares_and_field_figures(): void
    {
        $this->import($this->sample());

        $this->assertSame(0, collect(app(Points::class)->totals(User::query()->pluck('id')->all()))->sum('points'));

        $coordinator = User::factory()->coordinator($this->ward('Izzi Ward 01'))->create();
        $this->actingAs($coordinator)->get('/voters?filter=pu-canvass')->assertOk()
            ->assertSee('Ada Nweke')->assertSee('PU canvass')->assertSee('Open Space At Eke Market')->assertDontSee('Uche Ali');
        // Unverified is the field's work to check: the lists aren't in it.
        $this->actingAs($coordinator)->get('/voters?filter=unverified')->assertOk()->assertDontSee('Ada Nweke');
    }

    public function test_the_browse_page_groups_by_lga_ward_and_polling_unit(): void
    {
        $this->import($this->sample());
        $unit = PollingUnit::query()->where('inec_code', '10-01-001')->first();

        $this->actingAs($this->admin)->get(route('voters.pu-canvass'))->assertOk()
            ->assertSee('Izzi')->assertSee('Agbaja Ward')->assertSee('Ishieke Ward')->assertSee('10-01-001')->assertSee('Import a list');
        $this->actingAs($this->admin)->get(route('voters', ['pu' => $unit->id]))->assertOk()
            ->assertSee('Ada Nweke')->assertSee('Obi Eze')->assertDontSee('Chika Obi');

        // Staff see their own area only; only admins import.
        $elsewhere = User::factory()->lgaLeader($this->lga('Abakaliki')->id)->create();
        $this->actingAs($elsewhere)->get(route('voters.pu-canvass'))->assertOk()->assertDontSee('Agbaja Ward')->assertDontSee('Import a list');
        $this->import($this->sample(), $elsewhere)->assertForbidden();
    }

    public function test_a_file_without_the_columns_is_refused(): void
    {
        $this->actingAs($this->admin)->post(route('voters.pu-canvass.import'), [
            'file' => UploadedFile::fake()->createWithContent('pu.csv', "name,phone\nAda,0800\n"),
        ])->assertSessionHasErrors('file');
        $this->assertSame(0, Voter::query()->count());
    }
}
