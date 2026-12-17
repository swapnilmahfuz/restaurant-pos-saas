<?php

namespace Tests\Feature;

use App\Domain\Pos\BulkMenu;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\Staff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

/** Bulk menu upload: owner only, checked before saving, categories created, duplicates skipped, taxes per item, one-time confirm. */
class BulkMenuTest extends TestCase
{
    use RefreshDatabase;

    private const HEAD = "Food name,Category,Price,VAT %,VAT included? (Yes/No),SD %,SD included? (Yes/No),Service charge %,Service charge included? (Yes/No)\n";

    public function test_template_downloads_and_the_file_is_checked_then_saved_once(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        DB::table('menu_categories')->insert(['restaurant_id' => $tenant->id, 'name' => 'Beverages', 'created_at' => now(), 'updated_at' => now()]);
        $root = '/staff/branches/'.$branch->id.'/pos/manage/bulk';
        $this->as($owner)->get($root)->assertOk()->assertSee('Download template');
        $this->get($root.'/template.csv')->assertOk();
        $this->get($root.'/template.xlsx')->assertOk();
        $this->get('/staff/branches/'.$branch->id.'/pos/manage/items')->assertOk()->assertSee('Bulk menu upload');

        $csv = self::HEAD
            ."Chicken burger,Burgers,350,15,Yes,,,10,No\n"
            ."Fresh lime soda,beverages,90,15,No,,,,\n"          // existing category, other letter case
            ."Brownie,Desserts,150,,,,,,\n"
            ."Cold coffee,Beverages,abc,,,,,,\n"                  // bad price
            .",Desserts,100,,,,,,\n"                                // no name
            ."Cola,Soft drinks,60,15,Maybe,,,,\n"                   // bad Yes/No
            ."Chicken burger,Burgers,999,,,,,,\n";                  // same item again in the file
        $file = UploadedFile::fake()->createWithContent('menu.csv', $csv);
        $page = $this->post($root.'/check', ['file' => $file])->assertOk()->assertSee('Check before adding')->assertSee('Price must be a number above 0')->assertSee('Food name is empty')->assertSee('VAT included must be Yes or No')->assertSee('Skip');
        $this->assertSame(0, DB::table('menu_products')->count());                       // nothing saved by the check
        preg_match('/name="token" value="([0-9a-f-]{36})"/', $page->getContent(), $match);

        $this->post($root.'/confirm', ['token' => $match[1]])->assertRedirect($root);
        $this->get($root)->assertSee('3 food items added, 2 new categories created');
        $this->assertSame(3, DB::table('menu_products')->count());
        $this->assertSame(3, DB::table('menu_categories')->count());                     // Beverages was reused, Burgers and Desserts made
        $burger = DB::table('menu_products')->where('name', 'Chicken burger')->first();
        $this->assertSame(35000, (int) $burger->price_minor);
        $this->assertNull($burger->photo_path);
        $this->assertSame(1, DB::table('branch_products')->where('product_id', $burger->id)->where('available', true)->count());
        $taxes = DB::table('product_taxes as pt')->join('tax_rates as r', 'r.id', '=', 'pt.tax_rate_id')->where('pt.product_id', $burger->id)->pluck('pt.inclusive', 'r.kind')->all();
        $this->assertEquals(['vat' => 1, 'service' => 0], $taxes);                        // VAT inside the price, service charge on top
        $this->assertSame(0, DB::table('product_taxes')->where('product_id', DB::table('menu_products')->where('name', 'Brownie')->value('id'))->count());
        $this->assertDatabaseHas('pos_audit_events', ['event' => 'menu.bulk_import']);
        $this->get('/staff/branches/'.$branch->id.'/pos/manage/items')->assertSee('No photo yet');

        // the same confirmation again adds nothing; the same file again only skips
        $this->post($root.'/confirm', ['token' => $match[1]])->assertSessionHasErrors('file');
        $this->assertSame(3, DB::table('menu_products')->count());
        $again = $this->post($root.'/check', ['file' => UploadedFile::fake()->createWithContent('menu.csv', self::HEAD."Brownie,Desserts,175,,,,,,\n")])->assertOk();
        $this->assertStringNotContainsString('name="token"', $again->getContent());      // nothing to add
        $this->assertSame(15000, (int) DB::table('menu_products')->where('name', 'Brownie')->value('price_minor'));   // never overwritten
    }

    public function test_only_the_owner_can_use_it_and_files_are_validated(): void
    {
        [$tenant, $branch, $owner] = $this->fixture();
        $manager = $this->staff($tenant, $branch, 'manager');
        $root = '/staff/branches/'.$branch->id.'/pos/manage/bulk';
        $csv = UploadedFile::fake()->createWithContent('menu.csv', self::HEAD."Tea,Drinks,40,,,,,,\n");
        $this->as($manager)->get($root)->assertForbidden();
        $this->post($root.'/check', ['file' => $csv])->assertForbidden();
        $this->get($root.'/template.csv')->assertForbidden();

        $this->as($owner)->post($root.'/check', ['file' => UploadedFile::fake()->createWithContent('menu.txt', 'x')])->assertSessionHasErrors('file');
        $this->post($root.'/check', ['file' => UploadedFile::fake()->createWithContent('menu.csv', "Name,Cost\nTea,40\n")])->assertSessionHasErrors('file');   // not the template
        $this->post($root.'/check', ['file' => UploadedFile::fake()->createWithContent('menu.csv', self::HEAD)])->assertSessionHasErrors('file');                // no rows
        $rows = self::HEAD.str_repeat("Tea,Drinks,40,,,,,,\n", BulkMenu::MAX_ROWS + 1);
        $this->post($root.'/check', ['file' => UploadedFile::fake()->createWithContent('menu.csv', $rows)])->assertSessionHasErrors('file');                     // too many rows
        $this->assertSame(0, DB::table('menu_products')->count());

        // another business's owner cannot use a preview token of this one
        $other = $this->fixture('Other');
        $page = $this->as($owner)->post($root.'/check', ['file' => $csv]);
        preg_match('/name="token" value="([0-9a-f-]{36})"/', $page->getContent(), $match);
        $this->as($other[2])->post('/staff/branches/'.$other[1]->id.'/pos/manage/bulk/confirm', ['token' => $match[1]])->assertSessionHasErrors('file');
        $this->assertSame(0, DB::table('menu_products')->count());
    }

    public function test_an_excel_file_is_read_too(): void
    {
        [, $branch, $owner] = $this->fixture();
        $root = '/staff/branches/'.$branch->id.'/pos/manage/bulk';
        $path = BulkMenu::template('xlsx');
        $this->as($owner)->post($root.'/check', ['file' => new UploadedFile($path, 'menu.xlsx', null, null, true)])->assertOk()->assertSee('Chicken burger')->assertSee('350.00')->assertSee('VAT 15% included')->assertSee('Service charge 10% added');
    }

    public function test_numbers_typed_in_excel_cells_are_read_exactly(): void
    {
        [, $branch, $owner] = $this->fixture();
        $path = tempnam(sys_get_temp_dir(), 'x');
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(BulkMenu::HEADER));
        $writer->addRow(Row::fromValues(['Tea', 'Drinks', 250.5, 15, 'yes', 5, 'No', '', '']));
        $writer->close();
        $this->as($owner)->post('/staff/branches/'.$branch->id.'/pos/manage/bulk/check', ['file' => new UploadedFile($path, 'menu.xlsx', null, null, true)])->assertOk()->assertSee('250.50')->assertSee('VAT 15% included')->assertSee('SD 5% added');
    }

    private function fixture(string $name = 'Bistro'): array
    {
        $tenant = Restaurant::create(['name' => $name, 'email' => strtolower($name).'@example.test']);
        $branch = $tenant->branches()->create(['name' => 'Main']);
        $pos = DB::table('erp_modules')->where('code', 'pos')->value('id');
        DB::table('restaurant_entitlements')->insert(['restaurant_id' => $tenant->id, 'erp_module_id' => $pos, 'is_enabled' => true]);
        DB::table('branch_entitlements')->insert(['restaurant_id' => $tenant->id, 'branch_id' => $branch->id, 'erp_module_id' => $pos, 'is_enabled' => true]);

        return [$tenant, $branch, $this->staff($tenant, $branch, 'owner')];
    }

    private function staff(Restaurant $tenant, Branch $branch, string $role): Staff
    {
        $staff = $tenant->staff()->make(['name' => ucfirst($role), 'email' => $role.'@'.strtolower($tenant->name).'.test', 'password' => 'unused']);
        $staff->forceFill(['role' => $role])->save();
        $staff->branches()->attach($branch, ['restaurant_id' => $tenant->id]);

        return $staff->refresh();
    }

    private function as(Staff $staff): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        return $this->actingAs($staff, 'staff');
    }
}
