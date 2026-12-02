<?php
namespace Tests\Controllers\User;

use Auth;
use Session;

use Tests\TestCase;

class SessionControllerTest extends TestCase {
    public function testGetLogin()
    {
        $this->assertGuestAccessibleContent('GET', '/user/login');
    }

    public function testPostLogin()
    {
        $params = [
            'email' => 'test@monelytics.me',
            'password' => 'testtest'
        ];

        $this->call('POST', '/user/login', $params);
        $this->assertRedirectedTo('/dashboard');
        $this->assertTrue(Auth::check());
    }

    /**
     * 引数なしの withInput() は受け取った入力を全てセッションへ書く。
     * セッションは Redis に平文で載るため、間違えたパスワード (多くは
     * 正しいものの打ち間違い) がそこに残っていた。プロフィールの更新では
     * 外してあったが、ログインと会員登録には残っていた。
     */
    public function testFailedLoginDoesNotFlashThePassword()
    {
        $this->call('POST', '/user/login', [
            'email' => 'test@monelytics.me',
            'password' => 'wrong-password'
        ]);

        $this->assertRedirectedTo('/user/login');
        $this->assertSame(['email' => 'test@monelytics.me'], Session::get('_old_input'));
    }

    public function testLogout()
    {
        $this->assertGuestInaccessibleContent('POST', '/user/logout');

        $this->login();
        $this->call('POST', '/user/logout');
        $this->assertRedirectedTo('/');
        $this->assertTrue(Auth::guest());
    }

    /**
     * GET では受け付けない。受け付けると <img src="/user/logout"> を踏ませる
     * だけで他人をログアウトさせられる。
     *
     * 応答は 404。POST にしか載っていない URI なので以前は 405 だったが、
     * routes/web.php の fallback が GET を拾うようになった。
     */
    public function testLogoutRejectsGet()
    {
        $this->login();
        $this->call('GET', '/user/logout')->assertNotFound();
        $this->assertTrue(Auth::check(), 'GET でログアウトできてしまった');
        $this->logout();
    }
}
