<?php
namespace Tests\Controllers\Cost;

use DateTime;

use App\Models\Activity;
use Seeds\Test\ActivityCategoryItemTableSeeder;
use Tests\TestCase;

class ConstantControllerTest extends TestCase {
    private $default_count;

    protected function setUp(): void
    {
        parent::setUp();

        $activity = new Activity;
        $this->default_count = $activity->all()->count();
    }

    public function testCreate()
    {
        $this->assertUserOnlyContent('GET', '/cost/constant/create');
    }

    /**
     * 一覧・単体表示・編集の画面は持たない。@see VariableControllerTest
     *
     * どれも 404。一覧と単体表示は別の動詞で使う URI なので以前は 405 だったが、
     * routes/web.php の fallback が GET を拾うようになった。
     */
    public function testHasNoIndexOrShowRoute()
    {
        $this->login();

        $this->call('GET', '/cost/constant')->assertNotFound();
        $this->call('GET', '/cost/constant/1')->assertNotFound();
        $this->call('GET', '/cost/constant/1/edit')->assertNotFound();

        $this->logout();
    }

    public function testStore()
    {
        $this->login();
        // 月初を基準に引く。'-1 months' を今日から引くと、31 日 (と 3 月末) は
        // 前月に同じ日が無く当月へ繰り上がる。当月には初期データの行が
        // あるので新規登録にならず、件数の比較が落ちる。
        $datetime = new DateTime(date('Y-m-01') . ' -1 month');
        $target_month = $datetime->format('Y-m');
        $item_id = ActivityCategoryItemTableSeeder::TYPE_CONSTANT_EXPENSE_CREDIT_ENABLE;
        $params = [
            'activity_date' => [$target_month => [$item_id => $datetime->format('Y-m-d')]],
            'amount' => [$target_month => [$item_id => -1000]]
        ];

        $this->call(
            'POST',
            '/cost/constant',
            $params,
            [],
            [],
            ['HTTP_REFERER' => 'http://localhost/cost/constant/create']
        );
        $this->assertEquals($this->default_count + 1, Activity::all()->count());
        $this->assertRedirectedTo('/cost/constant/create');

        // 同じ月・同じ小項目をもう一度送ると、行は増えずに更新される。
        // 件数だけでは、検証で弾かれた場合も 500 の場合も見分けられない。
        $params['amount'][$target_month][$item_id] = -2500;

        $this->call('POST', '/cost/constant', $params)->assertSessionHasNoErrors();
        $this->assertEquals($this->default_count + 1, Activity::all()->count());
        $this->assertEquals(
            -2500,
            Activity::where('activity_category_item_id', $item_id)
                ->whereDate('activity_date', $datetime->format('Y-m-d'))
                ->value('amount')
        );
    }

    public function testDestroy()
    {
        $this->login();
        $this->call(
            'DELETE',
            '/cost/constant/1',
            [],
            [],
            [],
            ['HTTP_REFERER' => 'http://localhost/cost/constant/create']
        );
        $this->assertRedirectedTo('/cost/constant/create');
        $this->assertEquals(Activity::find(1), null);
    }

    /**
     * 月のキーは利用者が決められる。'.' を含めると Validator が規則のパスを
     * 階層に割り、検証される場所と保存される値が別になっていた。おとりの
     * amount[2024][05][5] が検証を通り、検証されていない amount[2024.05][5]
     * ('1e5') が保存へ進んだ。
     */
    public function testStoreRejectsMonthKeyThatSplitsTheRulePath()
    {
        $this->login();

        $this->call('POST', '/cost/constant', [
            'activity_date' => ['2024.05' => [5 => '2024-05-01']],
            'amount' => [
                '2024' => ['05' => [5 => 100]],
                '2024.05' => [5 => '1e5']
            ]
        ]);

        $this->assertEquals($this->default_count, Activity::all()->count());
    }

    /**
     * 通常のキーでも、整数でない額は保存しない。規則を値そのものへ当てる
     * 書き方に変えたので、変動収支と同じ規則が効いていることを見る。
     */
    public function testStoreRejectsNonIntegerAmount()
    {
        $this->login();
        $month = date('Y-m');

        $this->call('POST', '/cost/constant', [
            'activity_date' => [$month => [5 => $month . '-01']],
            'amount' => [$month => [5 => '1e5']]
        ]);

        $this->assertEquals($this->default_count, Activity::all()->count());
    }

    /**
     * 対象の月の外の日付は受け付けない。受け付けると別の月の行として保存され、
     * その月の同じ小項目が 2 行になる。入力画面は 1 行しか編集できない。
     */
    public function testStoreRejectsDateOutsideTheTargetMonth()
    {
        $this->login();
        $month = date('Y-m');
        // 月初を基準に引く。月末から 1 か月引くと当月へ繰り上がる日がある。
        $outside = date('Y-m-d', strtotime(date('Y-m-01') . ' -1 day'));

        $this->call('POST', '/cost/constant', [
            'activity_date' => [$month => [5 => $outside]],
            'amount' => [$month => [5 => -1000]]
        ]);

        // 件数では見分けられない。初期データに当月の行があり、通ってしまった
        // 場合はその行の日付が書き換わるだけで、件数は変わらない。
        $this->assertEquals(0, Activity::whereDate('activity_date', $outside)->count());
    }

    /**
     * activity_date が未送信でも文字列でも 500 にしない。以前は検証の前に
     * key() と foreach へ渡しており、TypeError になっていた。
     */
    public function testStoreSurvivesMalformedInput()
    {
        $this->login();

        $this->call('POST', '/cost/constant', [])->assertStatus(302);
        $this->call('POST', '/cost/constant', ['activity_date' => 'x'])->assertStatus(302);
        $this->call('POST', '/cost/constant', ['activity_date' => ['2024-05' => 'x']])->assertStatus(302);

        $this->assertEquals($this->default_count, Activity::all()->count());
    }
}
