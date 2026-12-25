<?php

namespace Tests\Feature;

use App\Models\Ebook;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Reading and downloading e-book files: login token required, permission checked on
 * every request, a reading request never acts as a download, and uploads must match
 * their format. Files go to a fake disk.
 *
 * Runs only on a local *_test database (tests/CreatesApplication.php refuses others):
 *   php artisan test --filter=EbookFileAccessTest
 */
class EbookFileAccessTest extends TestCase
{
    use DatabaseTransactions;

    private const PDF = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

    private array $roles = [];
    private int $bookId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        foreach (['admin', 'librarian', 'member'] as $name) {
            $this->roles[$name] = DB::table('roles')->where('name', $name)->value('id')
                ?? DB::table('roles')->insertGetId(['name' => $name]);
        }

        $categoryId = DB::table('categories')->insertGetId(['name' => 'ZZ Test Files']);
        $this->bookId = DB::table('books')->insertGetId([
            'title' => 'កុលាបប៉ៃលិន: Test/Book?', 'author' => 'Tester',
            'category_id' => $categoryId, 'isbn' => 'TEST-FILE-' . substr(uniqid(), -6),
        ]);
    }

    private function user(?string $role = 'member', string $status = 'active'): User
    {
        static $n = 0;
        $n++;

        return User::forceCreate([
            'name' => "File Tester {$n}", 'email' => "file-tester-{$n}-" . uniqid() . '@test.local',
            'password' => bcrypt('x'), 'role_id' => $role ? $this->roles[$role] : null, 'status' => $status,
        ]);
    }

    private function ebook(array $attributes = []): Ebook
    {
        Storage::disk('local')->put('ebooks/test.pdf', self::PDF);

        return Ebook::create($attributes + [
            'book_id' => $this->bookId, 'file_url' => 'ebooks/test.pdf', 'format' => 'pdf',
            'access_type' => 'public', 'license_type' => 'school', 'is_downloadable' => false,
        ]);
    }

    /** An upload whose type is detected from its real content, like a browser upload. */
    private function upload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'eb');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function epubBytes(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ep');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->setCompressionName('mimetype', \ZipArchive::CM_STORE);
        $zip->addFromString('META-INF/container.xml', '<container/>');
        $zip->close();

        return file_get_contents($path);
    }

    // ---- reading -------------------------------------------------------------------

    public function test_reading_needs_a_login(): void
    {
        $ebook = $this->ebook();

        $this->getJson("/api/ebooks/{$ebook->id}/file")->assertUnauthorized();
    }

    public function test_old_signed_link_route_is_gone(): void
    {
        $ebook = $this->ebook();

        $this->get("/api/ebooks/{$ebook->id}/stream?expires=9999999999&signature=x")->assertNotFound();
        $this->postJson("/api/ebooks/{$ebook->id}/read")->assertNotFound();
    }

    public function test_reading_serves_the_file_inline_and_uncached(): void
    {
        $ebook = $this->ebook(); // downloading is off: reading must still work
        Sanctum::actingAs($this->user());

        $response = $this->get("/api/ebooks/{$ebook->id}/file")->assertOk();

        $this->assertSame(self::PDF, $response->streamedContent());
        $this->assertStringStartsWith('inline', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame(0, $ebook->fresh()->download_count, 'Reading is not counted as a download.');
    }

    public function test_permission_is_checked_on_every_request(): void
    {
        $ebook = $this->ebook(['access_type' => 'member_only']);

        Sanctum::actingAs($this->user(null)); // logged in, but not a member
        $this->getJson("/api/ebooks/{$ebook->id}/file")->assertForbidden();
        $this->getJson("/api/ebooks/{$ebook->id}")->assertForbidden();
        $this->putJson("/api/ebooks/{$ebook->id}/progress", ['last_page' => 1, 'percentage' => 1])->assertForbidden();

        Sanctum::actingAs($this->user('member', 'suspended'));
        $this->getJson("/api/ebooks/{$ebook->id}/file")->assertForbidden();

        Sanctum::actingAs($this->user('member'));
        $this->get("/api/ebooks/{$ebook->id}/file")->assertOk();

        Sanctum::actingAs($this->user('librarian'));
        $this->get("/api/ebooks/{$ebook->id}/file")->assertOk();
    }

    public function test_public_ebooks_are_readable_by_any_active_account(): void
    {
        $ebook = $this->ebook(['access_type' => 'public']);
        Sanctum::actingAs($this->user(null));

        $this->get("/api/ebooks/{$ebook->id}/file")->assertOk();
    }

    // ---- downloading ---------------------------------------------------------------

    public function test_download_is_refused_when_not_downloadable(): void
    {
        Sanctum::actingAs($this->user());

        $off = $this->ebook(['is_downloadable' => false]);
        $this->postJson("/api/ebooks/{$off->id}/download")->assertForbidden()->assertJson(['code' => 'NOT_DOWNLOADABLE']);

        $licensed = $this->ebook(['is_downloadable' => true, 'license_type' => 'licensed']);
        $this->postJson("/api/ebooks/{$licensed->id}/download")->assertForbidden();
    }

    public function test_download_needs_read_permission_too(): void
    {
        $ebook = $this->ebook(['is_downloadable' => true, 'access_type' => 'member_only']);
        Sanctum::actingAs($this->user(null));

        $this->postJson("/api/ebooks/{$ebook->id}/download")->assertForbidden()->assertJson(['code' => 'EBOOK_FORBIDDEN']);
    }

    public function test_download_saves_the_file_named_after_the_khmer_title(): void
    {
        $ebook = $this->ebook(['is_downloadable' => true]);
        Sanctum::actingAs($this->user());

        $response = $this->post("/api/ebooks/{$ebook->id}/download")->assertOk();
        $disposition = $response->headers->get('Content-Disposition');

        $this->assertSame(self::PDF, $response->streamedContent());
        $this->assertStringStartsWith('attachment', $disposition);
        // UTF-8 name, with / and ? (refused by file systems) replaced
        $this->assertStringContainsString("filename*=utf-8''" . rawurlencode('កុលាបប៉ៃលិន Test Book.pdf'), $disposition);
        $this->assertStringContainsString('filename=ebook-' . $ebook->id . '.pdf', $disposition); // ASCII fallback
        $this->assertSame(1, $ebook->fresh()->download_count);
    }

    // ---- uploads must match their format --------------------------------------------

    private function store(UploadedFile $file, string $format)
    {
        Sanctum::actingAs($this->user('librarian'));

        return $this->postJson('/api/ebooks', [
            'book_id' => $this->bookId, 'file' => $file, 'format' => $format,
            'access_type' => 'public', 'license_type' => 'school',
        ]);
    }

    public function test_upload_matching_its_format_is_accepted(): void
    {
        $this->store($this->upload('book.pdf', self::PDF), 'pdf')->assertCreated();
        $this->store($this->upload('book.epub', $this->epubBytes()), 'epub')->assertCreated();
    }

    public function test_upload_with_the_wrong_format_is_rejected(): void
    {
        $this->store($this->upload('book.pdf', self::PDF), 'epub')
            ->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_renamed_file_is_rejected_by_its_content(): void
    {
        // An EPUB renamed to .pdf: right extension, wrong content
        $this->store($this->upload('book.pdf', $this->epubBytes()), 'pdf')
            ->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_format_cannot_change_without_a_new_file(): void
    {
        $ebook = $this->ebook();
        Sanctum::actingAs($this->user('librarian'));

        $this->putJson("/api/ebooks/{$ebook->id}", ['format' => 'epub'])
            ->assertUnprocessable()->assertJsonValidationErrors('format');
        $this->putJson("/api/ebooks/{$ebook->id}", ['format' => 'pdf', 'access_type' => 'member_only'])
            ->assertOk();
    }
}
