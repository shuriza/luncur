<?php

namespace Tests\Unit;

use App\Services\ContentStore;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class ContentStoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['luncur.content_disk' => 'local']);
        Storage::forgetDisk('local');
    }

    public function test_file_keys_reject_traversal_and_absolute_paths(): void
    {
        $store = app(ContentStore::class);

        $this->assertSame('sites/project/deployment/index.html', $store->fileKey(
            'sites/project/deployment',
            'index.html',
        ));
        $this->assertSame('index.html', $store->fileKey('', 'index.html'));

        $this->expectException(InvalidArgumentException::class);
        $store->fileKey('sites/project/deployment', '../secrets.txt');
    }

    public function test_destructive_prefix_operations_reject_unsafe_prefixes(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(ContentStore::class)->deletePrefix('../');
    }

    public function test_a_workspace_round_trips_through_the_local_content_store(): void
    {
        $store = app(ContentStore::class);
        $prefix = 'content-store-tests/'.Str::ulid();
        $workspace = storage_path('app/private/staging/'.Str::ulid());
        $destination = storage_path('app/private/staging/'.Str::ulid());
        File::ensureDirectoryExists($workspace);
        File::put($workspace.DIRECTORY_SEPARATOR.'index.html', '<h1>Round trip</h1>');
        File::ensureDirectoryExists($workspace.DIRECTORY_SEPARATOR.'assets');
        File::put($workspace.DIRECTORY_SEPARATOR.'assets'.DIRECTORY_SEPARATOR.'site.css', 'body{}');

        try {
            $store->publishWorkspace($workspace, $prefix);
            $this->assertSame([
                $prefix.'/assets/site.css',
                $prefix.'/index.html',
            ], tap($store->files($prefix), function (array &$files): void {
                sort($files);
            }));
            $this->assertFalse(
                File::isDirectory($workspace),
                'Publish harus menghabiskan workspace: pemanggil hanya membersihkannya di jalur gagal.',
            );
            $this->assertTrue($store->materializePrefix($prefix, $destination));
            $this->assertSame(
                '<h1>Round trip</h1>',
                File::get($destination.DIRECTORY_SEPARATOR.'index.html'),
            );
            $this->assertSame('body{}', File::get($destination.DIRECTORY_SEPARATOR.'assets'.DIRECTORY_SEPARATOR.'site.css'));
        } finally {
            $store->deletePrefix($prefix);
            File::deleteDirectory($workspace);
            File::deleteDirectory($destination);
        }
    }
}
