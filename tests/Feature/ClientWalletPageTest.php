<?php

namespace Tests\Feature;

use Tests\TestCase;

class ClientWalletPageTest extends TestCase
{
    public function test_client_spa_pages_are_served_by_the_spa(): void
    {
        foreach ([
            '/client',
            '/client/wallet',
            '/client/membership',
            '/client/consultations',
            '/client/cases',
            '/client/notifications',
            '/client/profile',
            '/paralegal',
            '/paralegal/verification',
            '/paralegal/marketplace',
            '/paralegal/consultations',
            '/paralegal/wallet',
            '/lawyer',
            '/lawyer/verification',
            '/lawyer/cases',
            '/lawyer/revenue',
            '/lawyer/wallet',
            '/forgot-password',
            '/reset-password',
            '/notifications',
            '/profile',
        ] as $path) {
            $this->get($path)
                ->assertOk()
                ->assertSee('<div id="app"></div>', false);
        }
    }
}
