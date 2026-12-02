<?php
namespace Tests;

/**
 * 流量制限がルートごとに数えられていることを固定する。
 *
 * throttle の鍵は既定では「ドメインと IP」だけで、ルートを含まない。名前を
 * 付けずに並べていたころは login・会員登録・問い合わせが 1 つのカウンタを
 * 分け合っていた。ログインを何度か間違えた人が問い合わせを送れなくなり、
 * 会員登録の 60 分の窓はログインを 1 回挟むだけで 10 分に縮んだ。
 *
 * ミドルウェアを外しても、名前を消しても、他のテストは 1 本も落ちない。
 */
class RateLimitTest extends TestCase {
    /**
     * @return int 上限に達するまでの回数
     */
    private function exhaustLogin(): int
    {
        [$max_attempts] = explode(',', config('app.rate_limits.login'));

        for ($i = 0; $i < $max_attempts; $i++) {
            $this->call('POST', '/user/login', ['email' => 'nobody@monelytics.me', 'password' => 'wrong'])
                ->assertRedirect('/user/login');
        }

        return (int) $max_attempts;
    }

    public function testLoginIsLimited()
    {
        $this->exhaustLogin();

        $this->call('POST', '/user/login', ['email' => 'nobody@monelytics.me', 'password' => 'wrong'])
            ->assertStatus(429);
    }

    public function testLoginAttemptsDoNotCountAgainstOtherForms()
    {
        $this->exhaustLogin();

        // どちらも検証エラーで戻る。429 でなければ別に数えられている。
        $this->call('POST', '/contact/send')->assertStatus(302);
        $this->call('POST', '/user')->assertStatus(302);
    }
}
