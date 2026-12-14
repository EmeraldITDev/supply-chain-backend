<?php

namespace Tests\Feature\Rfq;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RfqAuthPayloadTest extends TestCase
{
    use BuildsRfqs;
    use RefreshDatabase;

    public function test_auth_me_exposes_designated_requisition_creator_flag(): void
    {
        $creator = $this->creator();
        $token = $creator->createToken('test', ['*'], now()->addHour())->plainTextToken;

        $this->withToken($token)->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('designatedRequisitionCreator', true)
            ->assertJsonPath('designated_requisition_creator', true);

        $pm = $this->pm();
        $pmToken = $pm->createToken('test', ['*'], now()->addHour())->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($pmToken)->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('designatedRequisitionCreator', false);
    }
}
