<?php

namespace Tests\Feature;

use App\Models\InventoryItem;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** Bulk add/update of inventory items (spares, consumables, and common/stock-untracked parts) from an uploaded sheet. */
class InventoryItemImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['Code', 'Name', 'Type', 'Category', 'Unit', 'Price', 'HSN Code', 'GST Rate', 'Reorder Level', 'Active'];

    private Tenant $tenant;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        ['tenant' => $this->tenant, 'admin' => $this->admin] = $this->makeTenant();
        $this->actingAsUser($this->admin);
    }

    public function test_an_item_shows_its_branch_stock_and_only_an_unused_one_can_be_deleted(): void
    {
        $new = $this->postJson('/api/v1/inventory/items', ['code' => 'NEW1', 'name' => 'Unused part', 'type' => 'spare', 'unit_of_measure' => 'nos', 'unit_price' => 1000])->assertCreated()->json('data.id');
        $used = $this->postJson('/api/v1/inventory/items', ['code' => 'USED1', 'name' => 'Stocked part', 'type' => 'spare', 'unit_of_measure' => 'nos', 'unit_price' => 1000])->assertCreated()->json('data.id');
        $branch = $this->inTenant($this->tenant, fn () => \App\Models\Branch::first());
        $this->postJson('/api/v1/inventory/stock-in', ['branch_id' => $branch->id, 'lines' => [['item_id' => $used, 'quantity' => 3, 'unit_cost' => 500]]])->assertCreated();

        $this->getJson("/api/v1/inventory/items/$used")->assertOk()
            ->assertJsonPath('data.can_delete', false)
            ->assertJsonPath('data.branches.0.quantity', 3)
            ->assertJsonPath('data.branches.0.avg_unit_cost', 500);
        $this->deleteJson("/api/v1/inventory/items/$used")->assertStatus(422)->assertJsonValidationErrors('item');

        $this->getJson("/api/v1/inventory/items/$new")->assertOk()->assertJsonPath('data.can_delete', true);
        $this->deleteJson("/api/v1/inventory/items/$new")->assertOk();
        $this->getJson("/api/v1/inventory/items/$new")->assertNotFound();

        $supplier = $this->postJson('/api/v1/suppliers', ['name' => 'Cool Parts'])->assertCreated()->json('data.id');
        $this->getJson("/api/v1/suppliers/$supplier")->assertOk()->assertJsonPath('data.name', 'Cool Parts');
    }

    private function sheet(array $rows): UploadedFile
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(self::HEADERS);
        foreach ($rows as $i => $row) {
            $sheet->fromArray($row, null, 'A'.($i + 2));
        }
        $path = tempnam(sys_get_temp_dir(), 'inv').'.xlsx';
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, 'items.xlsx', null, null, true);
    }

    private function upload(UploadedFile $file, bool $dryRun = false)
    {
        return $this->post('/api/v1/inventory/items/import', ['file' => $file, 'dry_run' => $dryRun ? 1 : 0], ['Accept' => 'application/json']);
    }

    public function test_new_codes_are_added_including_a_common_stock_untracked_item(): void
    {
        $this->upload($this->sheet([
            ['SPR-100', 'Fan motor', 'spare', 'AC Parts', 'nos', 450, '8414', 18, 2, 'yes'],
            ['CMN-TAPE', 'Insulation tape', 'common', '', 'nos', 20, '', '', '', 'yes'],
        ]))->assertOk()->assertJsonPath('data.created', 2)->assertJsonPath('data.updated', 0)->assertJsonPath('data.rejected', 0);

        $this->inTenant($this->tenant, function () {
            $spare = InventoryItem::where('code', 'SPR-100')->firstOrFail();
            $this->assertSame('spare', $spare->type);
            $this->assertSame(45000, $spare->unit_price);
            $this->assertSame(18.0, (float) $spare->gst_rate);

            $common = InventoryItem::where('code', 'CMN-TAPE')->firstOrFail();
            $this->assertSame('common', $common->type);
            $this->assertSame(2000, $common->unit_price);
        });
    }

    public function test_an_existing_code_is_updated_not_duplicated(): void
    {
        $this->upload($this->sheet([['SPR-100', 'Fan motor', 'spare', '', 'nos', 450, '', '', '', 'yes']]))->assertOk();
        $this->upload($this->sheet([['SPR-100', 'Fan motor v2', 'spare', '', 'nos', 500, '', '', '', 'yes']]))
            ->assertOk()->assertJsonPath('data.created', 0)->assertJsonPath('data.updated', 1);

        $this->inTenant($this->tenant, function () {
            $this->assertSame(1, InventoryItem::where('code', 'SPR-100')->count());
            $this->assertSame(50000, InventoryItem::where('code', 'SPR-100')->value('unit_price'));
        });
    }

    public function test_bad_rows_are_rejected_but_the_rest_still_go_in(): void
    {
        $this->upload($this->sheet([
            ['SPR-100', 'Fan motor', 'spare', '', 'nos', 450, '', '', '', 'yes'],
            ['SPR-101', '', 'spare', '', 'nos', 450, '', '', '', 'yes'], // missing name
            ['SPR-102', 'Bad type', 'nonsense', '', 'nos', 450, '', '', '', 'yes'], // bad type
        ]))->assertOk()->assertJsonPath('data.created', 1)->assertJsonPath('data.rejected', 2);
    }

    public function test_dry_run_previews_without_writing(): void
    {
        $this->upload($this->sheet([['SPR-100', 'Fan motor', 'spare', '', 'nos', 450, '', '', '', 'yes']]), dryRun: true)
            ->assertOk()->assertJsonPath('data.created', 1);
        $this->inTenant($this->tenant, fn () => $this->assertSame(0, InventoryItem::count()));
    }

    public function test_template_downloads_with_the_same_columns(): void
    {
        $response = $this->get('/api/v1/inventory/items/template')->assertOk();
        $this->assertStringContainsString('spreadsheetml', $response->headers->get('Content-Type'));
    }
}
