<?php

namespace Tests\Unit;

use App\Support\PublicMediaPath;
use PHPUnit\Framework\TestCase;

class PublicMediaPathTest extends TestCase
{
    public function test_rejects_failed_upload_and_placeholder_values(): void
    {
        $this->assertNull(PublicMediaPath::normalize(false));
        $this->assertNull(PublicMediaPath::normalize(0));
        $this->assertNull(PublicMediaPath::normalize('0'));
        $this->assertNull(PublicMediaPath::normalize('false'));
        $this->assertNull(PublicMediaPath::normalize('null'));
        $this->assertNull(PublicMediaPath::normalize(''));
        $this->assertNull(PublicMediaPath::normalize(null));
    }

    public function test_keeps_real_storage_paths_and_urls(): void
    {
        $this->assertSame(
            'avatars/oEBO064wLYGsf6UcBr86G6teL7r2JwQq9bDvL0sl.jpg',
            PublicMediaPath::normalize('avatars/oEBO064wLYGsf6UcBr86G6teL7r2JwQq9bDvL0sl.jpg')
        );
        $this->assertSame(
            'https://api.edu.bigbridz.com/storage/avatars/photo.jpg',
            PublicMediaPath::normalize('https://api.edu.bigbridz.com/storage/avatars/photo.jpg')
        );
    }
}
