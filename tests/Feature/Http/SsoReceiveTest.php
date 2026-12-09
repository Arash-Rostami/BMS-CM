<?php

namespace Tests\Feature\Http;

use App\Models\User;
use App\Services\SsoTokenService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

class SsoReceiveTest extends TestCase
{
    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useMysql();
        DB::beginTransaction();

        $pair = sodium_crypto_sign_keypair();
        $this->secret = base64_encode(sodium_crypto_sign_secretkey($pair));

        config([
            'sso.issuer' => 'https://issuer.test',
            'sso.audience' => 'https://receiver.test',
            'sso.origins' => ['https://fateh.test', 'http://127.0.0.1:8000'],
            'sso.public_keys' => [base64_encode(sodium_crypto_sign_publickey($pair))],
            'sso.email_column' => 'email',
        ]);
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function useMysql(): void
    {
        $env = base_path('.env');
        if (is_file($env)) {
            $vals = [];
            foreach (explode("\n", (string) file_get_contents($env)) as $line) {
                if (preg_match('/^\s*(DB_HOST|DB_PORT|DB_DATABASE|DB_USERNAME|DB_PASSWORD)\s*=\s*(.*)$/', $line, $m)) {
                    $vals[$m[1]] = trim(preg_replace('/\s+#.*$/', '', trim($m[2])), "\"' \t");
                }
            }
            $map = ['DB_HOST' => 'host', 'DB_PORT' => 'port', 'DB_DATABASE' => 'database', 'DB_USERNAME' => 'username', 'DB_PASSWORD' => 'password'];
            foreach ($map as $envKey => $cfgKey) {
                if (isset($vals[$envKey])) {
                    config(['database.connections.mysql.'.$cfgKey => $vals[$envKey]]);
                }
            }
        }
        DB::purge('mysql');
        config(['database.default' => 'mysql']);
    }

    private function email(): string
    {
        return 'sso.'.uniqid().'@persolco.com';
    }

    private function claims(string $email, array $override = []): array
    {
        $now = time();

        return array_merge([
            'iss' => 'https://issuer.test',
            'aud' => 'https://receiver.test',
            'sub' => '1',
            'iat' => $now,
            'exp' => $now + 60,
            'jti' => uniqid('jti', true),
            'email' => $email,
            'name' => 'Sso Tester',
        ], $override);
    }

    private function token(string $email, array $override = []): string
    {
        return SsoTokenService::sign($this->claims($email, $override), $this->secret);
    }

    private function encode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function receive(string $assertion, array $extra = [], array $headers = ['Origin' => 'https://fateh.test'])
    {
        return $this->post(route('sso.receive'), ['assertion' => $assertion] + $extra, $headers);
    }

    private function assertDenied($response): void
    {
        $response->assertForbidden()->assertSee(__('errors/strings.sso_denied'));
        $this->assertGuest();
    }

    public function test_a_valid_assertion_signs_the_matching_user_in(): void
    {
        $email = $this->email();
        $user = User::factory()->create(['email' => $email]);

        $this->receive($this->token(strtoupper($email)))->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
    }

    public function test_a_safe_next_path_is_followed(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);

        $this->receive($this->token($email), ['next' => '/dashboard/users'])->assertRedirect('/dashboard/users');
    }

    #[DataProvider('unsafeNext')]
    public function test_an_unsafe_next_falls_back_to_home(string $next): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);

        $this->receive($this->token($email), ['next' => $next])->assertRedirect('/dashboard');
    }

    public static function unsafeNext(): array
    {
        return [
            'absolute' => ['https://evil.test/x'],
            'protocol relative' => ['//evil.test/x'],
            'traversal' => ['/a/../b'],
            'backslash' => ['/\\evil.test'],
            'no slash' => ['dashboard'],
            'scheme path' => ['/javascript:x'],
            'tab' => ["/a\tb"],
            'newline' => ["/a\nb"],
            'url in query' => ['/a?x=http://evil.test'],
            'inner backslash' => ['/a\\b'],
        ];
    }

    public function test_a_missing_or_non_string_email_claim_is_denied(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);
        $withoutEmail = $this->claims($email);
        unset($withoutEmail['email']);

        $this->assertDenied($this->receive(SsoTokenService::sign($withoutEmail, $this->secret)));
        $this->assertDenied($this->receive($this->token($email, ['email' => 123])));
        $this->assertDenied($this->receive($this->token($email, ['email' => [$email]])));
    }

    public function test_a_user_who_cannot_access_the_panel_is_denied(): void
    {
        $email = 'sso.'.uniqid().'@disallowed.test';
        User::factory()->create(['email' => $email]);

        $this->assertDenied($this->receive($this->token($email)));
    }

    public function test_a_soft_deleted_user_is_denied(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email])->delete();

        $this->assertDenied($this->receive($this->token($email)));
    }

    public function test_the_future_iat_skew_boundary(): void
    {
        $email = $this->email();
        $user = User::factory()->create(['email' => $email]);
        $inside = time() + 15;

        $this->receive($this->token($email, ['iat' => $inside, 'exp' => $inside + 30]))->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
        auth()->logout();

        $outside = time() + 45;
        $this->assertDenied($this->receive($this->token($email, ['iat' => $outside, 'exp' => $outside + 30])));
    }

    public function test_a_tampered_token_is_denied(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);
        [$header, , $signature] = explode('.', $this->token($email));
        $forged = $header.'.'.$this->encode(json_encode($this->claims($email, ['email' => 'other@persolco.com']))).'.'.$signature;

        $this->assertDenied($this->receive($forged));
    }

    public function test_an_expired_token_is_denied(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);

        $this->assertDenied($this->receive($this->token($email, ['iat' => time() - 300, 'exp' => time() - 240])));
    }

    public function test_a_wrong_audience_is_denied(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);

        $this->assertDenied($this->receive($this->token($email, ['aud' => 'https://other.test'])));
    }

    public function test_a_wrong_issuer_is_denied(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);

        $this->assertDenied($this->receive($this->token($email, ['iss' => 'https://other-issuer.test'])));
    }

    public function test_a_missing_or_empty_jti_is_denied(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);
        $withoutJti = $this->claims($email);
        unset($withoutJti['jti']);

        $this->assertDenied($this->receive(SsoTokenService::sign($withoutJti, $this->secret)));
        $this->assertDenied($this->receive($this->token($email, ['jti' => ''])));
    }

    public function test_a_lifetime_over_sixty_seconds_is_denied(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);

        $this->assertDenied($this->receive($this->token($email, ['iat' => time(), 'exp' => time() + 61])));
    }

    public function test_an_iat_far_in_the_future_is_denied(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);

        $this->assertDenied($this->receive($this->token($email, ['iat' => time() + 100, 'exp' => time() + 150])));
    }

    public function test_an_exp_earlier_than_iat_is_denied(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);

        $this->assertDenied($this->receive($this->token($email, ['iat' => time(), 'exp' => time() - 5])));
    }

    public function test_a_successful_login_rotates_the_session_id(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);
        $this->startSession();
        $before = session()->getId();

        $this->receive($this->token($email))->assertRedirect('/dashboard');

        $this->assertNotSame($before, session()->getId());
    }

    #[DataProvider('wrongAlgs')]
    public function test_a_wrong_algorithm_is_denied(string $alg): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);
        $data = $this->encode(json_encode(['alg' => $alg, 'typ' => 'JWT'])).'.'.$this->encode(json_encode($this->claims($email)));
        $signature = $this->encode(sodium_crypto_sign_detached($data, base64_decode($this->secret, true)));

        $this->assertDenied($this->receive($data.'.'.$signature));
    }

    public static function wrongAlgs(): array
    {
        return ['none' => ['none'], 'hs256' => ['HS256']];
    }

    public function test_a_token_cannot_be_replayed(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);
        $token = $this->token($email);

        $this->receive($token)->assertRedirect('/dashboard');
        auth()->logout();

        $this->assertDenied($this->receive($token));
    }

    public function test_zero_matching_users_is_denied(): void
    {
        $this->assertDenied($this->receive($this->token($this->email())));
    }

    public function test_several_matching_users_is_denied(): void
    {
        $email = $this->email();
        User::factory()->count(2)->create(['email' => $email]);

        $this->assertDenied($this->receive($this->token($email)));
    }

    public function test_accounts_whose_emails_differ_only_by_whitespace_count_as_several_matches(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);
        User::factory()->create(['email' => $email.' ']);

        $this->assertDenied($this->receive($this->token($email)));
    }

    public function test_an_inactive_user_is_denied(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email, 'status' => 'inactive']);

        $this->assertDenied($this->receive($this->token($email)));
    }

    public function test_a_missing_assertion_or_disabled_receiver_is_denied(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);

        $this->assertDenied($this->post(route('sso.receive'), [], ['Origin' => 'https://fateh.test']));

        config(['sso.public_keys' => []]);
        $this->assertDenied($this->receive($this->token($email)));
    }

    public function test_a_missing_origin_is_denied(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);

        $this->assertDenied($this->receive($this->token($email), [], []));
    }

    public function test_a_wrong_origin_is_denied(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);

        $this->assertDenied($this->receive($this->token($email), [], ['Origin' => 'https://evil.test']));
        $this->assertDenied($this->receive($this->token($email), [], ['Origin' => 'https://fateh.test/']));
    }

    public function test_the_second_listed_origin_is_accepted(): void
    {
        $email = $this->email();
        $user = User::factory()->create(['email' => $email]);

        $this->receive($this->token($email), [], ['Origin' => 'http://127.0.0.1:8000'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user);
    }

    public function test_an_unlisted_origin_is_denied(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);

        $this->assertDenied($this->receive($this->token($email), [], ['Origin' => 'http://127.0.0.1:9000']));
    }

    public function test_an_empty_origin_list_disables_the_receiver(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);
        config(['sso.origins' => []]);

        $this->assertDenied($this->receive($this->token($email)));
    }

    public function test_the_frame_header_lists_every_origin_on_a_web_response(): void
    {
        $this->get('/')->assertHeader('Content-Security-Policy', "frame-ancestors 'self' https://fateh.test http://127.0.0.1:8000");
    }

    public function test_no_frame_header_is_sent_when_the_origin_list_is_empty(): void
    {
        config(['sso.origins' => []]);

        $this->get('/')->assertHeaderMissing('Content-Security-Policy');
    }

    public function test_a_blank_email_claim_is_denied(): void
    {
        $email = $this->email();
        User::factory()->create(['email' => $email]);

        $this->assertDenied($this->receive($this->token($email, ['email' => '   '])));
        $this->assertDenied($this->receive($this->token($email, ['email' => ''])));
    }

    public function test_an_accent_twin_email_is_denied(): void
    {
        $local = 'sso'.uniqid();
        User::factory()->create(['email' => $local.'.admín@persolco.com']);

        $this->assertDenied($this->receive($this->token($local.'.admin@persolco.com')));
    }

    public function test_the_receive_path_is_exempt_from_csrf_verification(): void
    {
        $method = new ReflectionMethod(ValidateCsrfToken::class, 'getExcludedPaths');

        $this->assertContains('sso/receive', $method->invoke($this->app->make(ValidateCsrfToken::class)));
    }
}
