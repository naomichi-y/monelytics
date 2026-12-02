<?php
namespace Tests\Services;

use Cache;
use DB;

use App\Libraries\Calendar;
use App\Libraries\Condition\BaseDateCondition;
use App\Libraries\Condition\MonthlySummaryCondition;
use Seeds\Test\ActivityCategoryItemTableSeeder;
use Seeds\Test\ActivityCategoryTableSeeder;
use Tests\TestCase;

/**
 * 論理削除した大項目・小項目の収支が、集計に戻ってこないことを固定する。
 *
 * 削除は連鎖するので、普通に画面から消せば子も一緒に消える。ここで見るのは
 * 親だけが消えた行で、連鎖が所有者の一致する行にしか及ばないために起こり
 * うる。JOIN した表の 1 つでも delete_date を見忘れると、その行が集計に出る。
 * 固定収支の入力画面と月別集計は大項目を、カレンダーは小項目と大項目の
 * 両方を見ていなかった。
 *
 * モデルを通さず delete_date を直接書くのは、連鎖を起こさずに親だけを
 * 消した状態を作るため。
 */
class SoftDeletedJoinTest extends TestCase {
    private $activity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activity = app('App\Services\ActivityService');

        // カレンダーが祝日を取りに外へ出て行かないようにする。
        Cache::put(Calendar::CACHE_KEY, [], 60);
    }

    private function deleteOnly(string $table, int $id): void
    {
        DB::table($table)->where('id', $id)->update(['delete_date' => date('Y-m-d H:i:s')]);
    }

    public function testConstantCostsLeaveOutDeletedCategory()
    {
        $this->deleteOnly('activity_categories', ActivityCategoryTableSeeder::TYPE_CONSTANT_EXPENSE);

        $costs = $this->activity->getConstantCosts($this->getUser()->id, date('Y-m'));

        $this->assertArrayNotHasKey(ActivityCategoryTableSeeder::TYPE_CONSTANT_EXPENSE, $costs);
        $this->assertArrayHasKey(ActivityCategoryTableSeeder::TYPE_CONSTANT_INCOME, $costs);
    }

    public function testMonthlySummaryLeavesOutDeletedCategory()
    {
        $condition = new MonthlySummaryCondition(['date_month' => date('Y-m')]);
        $before = $this->activity->getMonthlySummary($this->getUser()->id, $condition)['total_amount'];

        $this->deleteOnly('activity_categories', ActivityCategoryTableSeeder::TYPE_CONSTANT_EXPENSE);

        $after = $this->activity->getMonthlySummary($this->getUser()->id, $condition)['total_amount'];

        // 初期データは小項目ごとに -1,000 円が 1 件。大項目には小項目が 2 つある。
        $this->assertSame($before + 2000, $after);
    }

    public function testCalendarLeavesOutDeletedItemAndCategory()
    {
        $before = $this->today();

        $this->deleteOnly('activity_category_items', ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_ENABLE);
        $this->deleteOnly('activity_categories', ActivityCategoryTableSeeder::TYPE_CONSTANT_EXPENSE);

        $after = $this->today();

        $this->assertEquals($before['variable_amount'] + 1000, $after['variable_amount']);
        $this->assertEquals($before['constant_amount'] + 2000, $after['constant_amount']);
    }

    /**
     * @return array カレンダーのうち今日のセル
     */
    private function today(): array
    {
        $calendar = $this->activity->getCalendar(
            $this->getUser()->id,
            new BaseDateCondition(['date_month' => date('Y-m')])
        );

        foreach ($calendar as $week) {
            foreach ($week as $cell) {
                if (($cell['date'] ?? null) === date('Y-m-d')) {
                    return $cell;
                }
            }
        }

        $this->fail('カレンダーに今日が無い');
    }
}
