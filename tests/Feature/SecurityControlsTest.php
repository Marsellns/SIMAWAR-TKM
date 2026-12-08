<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class SecurityControlsTest extends TestCase
{
    use RefreshDatabase;

    public function test_exported_text_that_looks_like_a_formula_stays_text(): void
    {
        $export = new class implements FromArray {
            public function array(): array
            {
                return [['=HYPERLINK("https://attacker.invalid","Klik")', '-5', 'Site Biasa', '=']];
            }
        };

        $path = tempnam(sys_get_temp_dir(), 'formula-export-');
        try {
            file_put_contents($path, Excel::raw($export, ExcelFormat::XLSX));
            $book = IOFactory::load($path);
            $sheet = $book->getActiveSheet();

            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('A1')->getDataType());
            $this->assertSame('=HYPERLINK("https://attacker.invalid","Klik")', $sheet->getCell('A1')->getValue());
            // Ordinary values keep their normal typing.
            $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('B1')->getDataType());
            $this->assertSame('Site Biasa', $sheet->getCell('C1')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }

    public function test_images_may_only_load_from_known_hosts(): void
    {
        $csp = (string) $this->get('/login')->headers->get('Content-Security-Policy');

        preg_match('/img-src ([^;]+);/', $csp, $match);
        $sources = explode(' ', trim($match[1] ?? ''));
        $this->assertNotContains('https:', $sources);
        $this->assertContains('https://tile.openstreetmap.org', $sources);
        $this->assertContains("'self'", $sources);
    }

    public function test_repeated_failed_logins_lock_one_account_without_blocking_others(): void
    {
        $user = User::factory()->create(['email' => 'target@example.test', 'password' => 'Secure!Pass123', 'account_status' => 'approved']);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password'])
                ->assertSessionHasErrors('email');
        }

        // Even the right password is refused while this account+IP is locked.
        $this->post('/login', ['email' => $user->email, 'password' => 'Secure!Pass123'])
            ->assertSessionHasErrors('email');
        $this->assertStringStartsWith('Too many login attempts', session('errors')->first('email'));
        $this->assertGuest();

        $other = User::factory()->create(['email' => 'other@example.test', 'password' => 'Other!Pass12345', 'account_status' => 'approved']);
        $this->post('/login', ['email' => $other->email, 'password' => 'Other!Pass12345'])->assertRedirect();
        $this->assertAuthenticatedAs($other);
    }
}
