<?php

namespace Tests\Feature;

use Tests\TestCase;

class TrustProxiesTest extends TestCase
{
    public function test_forwarded_proto_https_generates_https_urls(): void
    {
        $response = $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])
            ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Port' => '443'])
            ->get('/login');

        $response->assertOk();
        $this->assertTrue(request()->isSecure());
        $this->assertStringStartsWith('https://', route('login'));
    }
}
