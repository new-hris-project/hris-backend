<?php

namespace Tests\Feature\Hris;

use App\Services\Hris\TwoFactor;
use Illuminate\Support\Facades\DB;

class TwoFactorTest extends HrisTestCase
{
    public function test_the_code_follows_rfc_6238(): void
    {
        // RFC 6238 test secret "12345678901234567890" in base32, time 59 → 94287082 (8 digits) → 287082 (6 digits)
        $this->assertSame('287082', app(TwoFactor::class)->code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', TwoFactor::step(59)));
        $this->assertSame('081804', app(TwoFactor::class)->code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', TwoFactor::step(1111111109)));
    }

    public function test_two_step_sign_in_asks_for_a_code_that_works_once_and_an_administrator_can_reset_it(): void
    {
        $tf = app(TwoFactor::class);
        $g = $this->group('ADM', 'Administrator');
        $this->account('admin1', $g);
        $id = $this->account('u1', $this->group('ORD'));
        $this->signIn('u1')->assertOk()->assertJsonPath('data.two_factor', false);
        $secret = $this->api('POST', 'auth/2fa/setup')->assertOk()->json('data.secret');
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        $this->assertStringNotContainsString($secret, json_encode(DB::connection('hris')->table('users')->get()));
        $this->api('POST', 'auth/2fa/enable', ['code' => $tf->code($secret, TwoFactor::step()), 'password' => 'Wrong-pass-1'])->assertStatus(422)->assertJsonPath('code', 'WRONG');
        $this->api('POST', 'auth/2fa/enable', ['code' => '000000', 'password' => self::PASSWORD])->assertStatus(422);
        $this->api('POST', 'auth/2fa/enable', ['code' => $tf->code($secret, TwoFactor::step()), 'password' => self::PASSWORD])->assertOk()->assertJsonPath('data.two_factor', true);

        $login = fn (array $more) => $this->api('POST', 'auth/login', ['user_id' => 'u1', 'password' => self::PASSWORD] + $more);
        $login([])->assertStatus(401)->assertJsonPath('code', 'CODE_NEEDED');
        $login(['code' => '123'])->assertStatus(401)->assertJsonPath('code', 'WRONG_CODE');
        // the code of the enable step was used; the next step works once
        DB::connection('hris')->table('users')->where('id', $id)->update(['totp_last_step' => TwoFactor::step() - 2, 'failed_attempts' => 0]);
        $code = $tf->code($secret, TwoFactor::step());
        $login(['code' => $code])->assertOk()->assertJsonPath('data.two_factor', true);
        $login(['code' => $code])->assertStatus(401)->assertJsonPath('code', 'WRONG_CODE');

        $this->signIn('admin1')->assertOk();
        $user = collect($this->api('GET', 'users')->assertOk()->json('data'))->firstWhere('user_id', 'u1');
        $this->assertTrue($user['two_factor']);
        $this->api('POST', "users/$id/reset-2fa", ['version' => $user['version']])->assertOk()->assertJsonPath('data.two_factor', false);
        $this->signIn('u1')->assertOk();
    }
}
