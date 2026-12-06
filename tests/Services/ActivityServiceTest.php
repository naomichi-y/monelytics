<?php
namespace Tests\Services;

use DB;

use App\Http\Controllers\GadgetController;
use App\Libraries\Condition\DailyPaginateCondition;
use App\Libraries\Condition\MonthlySummaryCondition;
use App\Libraries\Condition\RankingCondition;
use App\Libraries\Condition\YearlySummaryCondition;
use App\Libraries\Condition\YearlyTrendCondition;
use App\Models\Activity;
use App\Models\ActivityCategory;
use App\Models\ActivityCategoryItem;
use App\Models\User;
use App\Services\ActivityService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Seeds\Test\ActivityCategoryItemTableSeeder;
use Seeds\Test\ActivityCategoryTableSeeder;
use Tests\TestCase;

class ActivityServiceTest extends TestCase {
    private $activity;

    protected function setUp(): void
    {
        parent::setUp();

        $this->activity = app('App\Services\ActivityService');
    }

    public function testCreateVariableCosts()
    {
        $user = $this->getUser();
        $params = [
            'activity_date' => [date('Y-m-d')],
            'activity_category_item_id' => [ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_ENABLE],
            'amount' => [100],
            'location' => [''],
            'content' => [''],
            'credit_flag' => [Activity::CREDIT_FLAG_USE],
            'special_flag' => [Activity::SPECIAL_FLAG_USE]
        ];

        $before_count = Activity::count();
        $this->assertEquals($this->activity->createVariableCosts($user->id, $params), true);
        $this->assertEquals($before_count, Activity::count() - 1);

        $activity = Activity::limit(1)->orderBy('id', 'desc')->get()->first();
        $this->assertEquals($activity->amount, -100);

        $params['activity_category_item_id'] = [ActivityCategoryItemTableSeeder::TYPE_VARIABLE_INCOME_CREDIT_ENABLE];
        $params['amount'] = [-100];
        $this->assertEquals($this->activity->createVariableCosts($user->id, $params), true);
        $activity = Activity::limit(1)->orderBy('id', 'desc')->get()->first();
        $this->assertEquals($activity->amount, 100);
    }

    /**
     * 前月の欄は、前月の月別集計に出ている数字と同じでなければならない。
     * 横に並べて見比べるための欄なので、集計の仕方が違うと数字が合わず、
     * どちらかが間違っているように見える。変動収支も固定収支も並べる。
     *
     * 向きも集計表に揃える (支出は負)。差額で出していたころは、差の符号を
     * どちらへ向けても負の額の隣で読み違えが起きた。
     */
    public function testPreviousMonthSummaryMatchesPreviousMonthReport()
    {
        $variable_expense = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;
        $constant_expense = ActivityCategoryItemTableSeeder::TYPE_CONSTANT_EXPENSE_CREDIT_DISABLE;
        $variable_income = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_INCOME_CREDIT_DISABLE;

        $result = $this->createComparisonFixture();

        $this->assertSame(-1000, $result['groups'][$variable_expense]);
        $this->assertSame(-1000, $result['groups'][$constant_expense]);
        $this->assertSame(1000, $result['groups'][$variable_income]);

        $this->assertSame(['income' => 1000, 'expense' => -2000, 'total' => -1000], $result['totals']);

        // 前月そのものを月別集計で開いたときと同じ数字であること。
        $report = $this->activity->getMonthlySummary(
            $this->getUser()->id,
            new MonthlySummaryCondition(['date_month' => $this->monthBefore(3)])
        );

        foreach ($report['category_summary'] as $cost_summary) {
            foreach ($cost_summary as $activity_category_summary) {
                foreach ($activity_category_summary['data'] as $activity_category_item_id => $item_summary) {
                    $this->assertSame($item_summary['group_amount'], $result['groups'][$activity_category_item_id]);
                }
            }
        }

        $this->assertSame($report['total_amount'], $result['totals']['total']);
    }

    /**
     * 集計表は記録のない小項目も行に並べる。前月に記録が無ければ、空欄では
     * なく 0 を返す。隣の欄と同じく「0 円」と出るので、使わなかったのか
     * 比べられなかったのかを取り違えない。
     */
    public function testPreviousMonthSummaryReturnsZeroForItemWithoutRecord()
    {
        $month = $this->monthBefore(2);
        $group = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;

        $this->createActivity($group, $month . '-05', -1000);

        $result = $this->getPreviousMonthSummary($month);

        $this->assertSame(0, $result['groups'][$group]);
        $this->assertSame(['income' => 0, 'expense' => 0, 'total' => 0], $result['totals']);
    }

    /**
     * 過去の月を見ているときは、前月も月末まで丸ごと出す。前後の月は混ぜない。
     */
    public function testPreviousMonthSummaryUsesWholePreviousMonth()
    {
        $month = $this->monthBefore(2);
        $previous_month = $this->monthBefore(3);
        $group = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;

        $this->createActivity($group, $previous_month . '-01', -500);
        $this->createActivity($group, $this->lastDayOf($previous_month), -500);

        // 見ている月と、前月のさらに前の月は入らない。
        $this->createActivity($group, $month . '-01', -9999);
        $this->createActivity($group, $this->lastDayOf($this->monthBefore(4)), -9999);

        $result = $this->getPreviousMonthSummary($month);

        $this->assertSame(-1000, $result['groups'][$group]);
        $this->assertNull($result['cut_day']);
    }

    /**
     * 当月を見ているときは、前月も今日と同じ日で切る。月末まで経っていない
     * 額を前月の丸ごとと並べると、必ず前月のほうが多く見える。
     *
     * 切った日は返して見出しに出す。出さないと、前月の月別集計と数字が
     * 合わずに間違って見える。
     */
    public function testPreviousMonthSummaryCutsCurrentMonthAtToday()
    {
        $result = $this->getPreviousMonthSummary(date('Y-m'));

        $previous_end_date = $result['period']['previous_end_date'];
        $is_whole_month = $previous_end_date === date('Y-m-t', strtotime($result['period']['previous_begin_date']));

        $this->assertSame($is_whole_month ? null : (int) date('j', strtotime($previous_end_date)), $result['cut_day']);
    }

    /**
     * 比べた 2 つの期間を返す。当月は今日で切り、前月も同じ日数で切る。
     */
    public function testPreviousMonthSummaryReturnsComparedPeriod()
    {
        $result = $this->getPreviousMonthSummary(date('Y-m'));

        $previous_begin_date = date('Y-m-01', strtotime(date('Y-m-01') . ' -1 month'));
        $day = min((int) date('j'), (int) date('t', strtotime($previous_begin_date)));

        $this->assertSame([
            'begin_date' => date('Y-m-01'),
            'end_date' => date('Y-m-d'),
            'previous_begin_date' => $previous_begin_date,
            'previous_end_date' => date('Y-m-', strtotime($previous_begin_date)) . sprintf('%02d', $day)
        ], $result['period']);
    }

    /**
     * 前月からの増減は額の大きさで取る。支出は DB 上負だが、使った額が
     * 増えたら正になる。収入と向きを揃え、矢印 1 つで表せるようにするため。
     * 増えたことの良し悪しは収支で逆になるので、収支の種類も返す。
     */
    public function testMonthOverMonthChangesCompareMagnitude()
    {
        $month = $this->monthBefore(2);
        $previous_month = $this->monthBefore(3);
        $expense = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;
        $income = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_INCOME_CREDIT_DISABLE;

        $this->createActivity($expense, $previous_month . '-05', -1000);
        $this->createActivity($expense, $month . '-05', -2600);
        $this->createActivity($income, $previous_month . '-05', 5000);
        $this->createActivity($income, $month . '-05', 4100);

        $condition = new MonthlySummaryCondition(['date_month' => $month]);
        $summary = $this->activity->getMonthlySummary($this->getUser()->id, $condition);
        $changes = $this->activity->getMonthOverMonthChanges($summary, $this->getPreviousMonthSummary($month));

        $this->assertSame(['difference' => 1600, 'balance_type' => ActivityCategory::BALANCE_TYPE_EXPENSE], $changes[$expense]);
        $this->assertSame(['difference' => -900, 'balance_type' => ActivityCategory::BALANCE_TYPE_INCOME], $changes[$income]);

        // 両月とも記録のない小項目は差が 0 (画面には何も出ない)。
        $this->assertSame(0, $changes[ActivityCategoryItemTableSeeder::TYPE_CONSTANT_EXPENSE_CREDIT_DISABLE]['difference']);
    }

    /**
     * 比べる期間を決められない (「未指定」など) ときは何も返さない。前月の側に
     * ない小項目も返さない。0 円として扱うと、作っただけで「増えた」と出る。
     */
    public function testMonthOverMonthChangesSkipWhatCannotBeCompared()
    {
        $month = $this->monthBefore(2);
        $expense = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;
        $summary = $this->activity->getMonthlySummary(
            $this->getUser()->id,
            new MonthlySummaryCondition(['date_month' => $month])
        );

        $empty = ['groups' => [], 'totals' => [], 'period' => [], 'cut_day' => null, 'month' => null];
        $this->assertSame([], $this->activity->getMonthOverMonthChanges($summary, $empty));

        $previous = $this->getPreviousMonthSummary($month);
        unset($previous['groups'][$expense]);

        $this->assertArrayNotHasKey($expense, $this->activity->getMonthOverMonthChanges($summary, $previous));
    }

    /**
     * 前々月の欄も、前々月そのものの月別集計と同じ数字を出す。前月や見ている
     * 月は混ぜない。見出しに出す月も返す。
     */
    public function testMonthBeforePreviousSummaryUsesThatWholeMonth()
    {
        $month = $this->monthBefore(2);
        $target_month = $this->monthBefore(4);
        $group = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;

        $this->createActivity($group, $target_month . '-01', -700);
        $this->createActivity($group, $this->lastDayOf($target_month), -300);

        // 見ている月、前月、前々月のさらに前は入らない。
        $this->createActivity($group, $month . '-05', -9999);
        $this->createActivity($group, $this->monthBefore(3) . '-05', -9999);
        $this->createActivity($group, $this->lastDayOf($this->monthBefore(5)), -9999);

        $result = $this->getPreviousMonthSummary($month, [], 2);

        $this->assertSame(-1000, $result['groups'][$group]);
        $this->assertSame($target_month, $result['month']);
        $this->assertNull($result['cut_day']);
        $this->assertSame([
            'begin_date' => $month . '-01',
            'end_date' => $this->lastDayOf($month),
            'previous_begin_date' => $target_month . '-01',
            'previous_end_date' => $this->lastDayOf($target_month)
        ], $result['period']);

        $report = $this->activity->getMonthlySummary(
            $this->getUser()->id,
            new MonthlySummaryCondition(['date_month' => $target_month])
        );
        $this->assertSame($report['total_amount'], $result['totals']['total']);
    }

    /**
     * 当月を見ているときは、前々月も前月と同じく今日と同じ日で切る。並べた欄の
     * 日数が揃っていないと横に見比べられない。前々月に同じ日がなければ末日。
     */
    public function testMonthBeforePreviousSummaryCutsCurrentMonthAtToday()
    {
        $result = $this->getPreviousMonthSummary(date('Y-m'), [], 2);

        $target_begin_date = $this->monthBefore(2) . '-01';
        $last_day = (int) date('t', strtotime($target_begin_date));
        $day = min((int) date('j'), $last_day);

        $this->assertSame($this->monthBefore(2), $result['month']);
        $this->assertSame($target_begin_date, $result['period']['previous_begin_date']);
        $this->assertSame($this->monthBefore(2) . '-' . sprintf('%02d', $day), $result['period']['previous_end_date']);
        $this->assertSame($day < $last_day ? $day : null, $result['cut_day']);
    }

    /**
     * 過去の月は、比べた期間も月末まで。
     */
    public function testPreviousMonthSummaryReturnsWholePeriodForPastMonth()
    {
        $month = $this->monthBefore(2);
        $previous_month = $this->monthBefore(3);

        $result = $this->getPreviousMonthSummary($month);

        $this->assertSame([
            'begin_date' => $month . '-01',
            'end_date' => $this->lastDayOf($month),
            'previous_begin_date' => $previous_month . '-01',
            'previous_end_date' => $this->lastDayOf($previous_month)
        ], $result['period']);
    }

    /**
     * 変動支出だけを小項目ごとに集め、前月同時点との差額を添える。
     */
    public function testVariableExpenseComparisonReturnsDifferencePerGroup()
    {
        $group = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;
        $previous_month = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));

        DB::table('activities')->truncate();

        $this->createActivity($group, date('Y-m-d'), -3000);
        $this->createActivity($group, $previous_month . '-01', -2000);

        $result = $this->activity->getVariableExpenseComparison($this->getUser()->id, 5);

        // 支出は負で記録されている。使った額として正で返す。
        $this->assertSame(3000, $result['groups'][0]['amount']);
        $this->assertSame(2000, $result['groups'][0]['previous_amount']);
        $this->assertSame(1000, $result['groups'][0]['difference']);

        $this->assertSame(3000, $result['total']['amount']);
        $this->assertSame(1000, $result['total']['difference']);
    }

    /**
     * 棒の基準は、今月と先月を通した最大額。今月の最大値だけを基準にすると、
     * 先月のほうが多かった小項目で先月の棒が枠からはみ出す。
     */
    public function testVariableExpenseComparisonScalesBarsAcrossBothMonths()
    {
        $group = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;
        $other = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_ENABLE;
        $previous_month = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));

        DB::table('activities')->truncate();

        // 今月の最大は 3,000 だが、先月は 5,000 使っていた小項目がある。
        $this->createActivity($group, date('Y-m-d'), -3000);
        $this->createActivity($other, date('Y-m-d'), -1000);
        $this->createActivity($other, $previous_month . '-01', -5000);

        $result = $this->activity->getVariableExpenseComparison($this->getUser()->id, 5);

        $this->assertSame(5000, $result['largest_amount']);

        // どの棒も基準を超えない。
        foreach ($result['groups'] as $group_result) {
            $this->assertLessThanOrEqual($result['largest_amount'], $group_result['amount']);
            $this->assertLessThanOrEqual($result['largest_amount'], $group_result['previous_amount']);
        }
    }

    /**
     * 基準は画面に並べる分だけで決める。絞って落とした小項目まで含めると、
     * 出ていない棒に合わせて残りが一斉に短くなる。
     */
    public function testVariableExpenseComparisonScalesBarsToTheVisibleGroups()
    {
        DB::table('activities')->truncate();

        $this->createActivity(ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_ENABLE, date('Y-m-d'), -3000);
        $this->createActivity(ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE, date('Y-m-d'), -1000);

        $result = $this->activity->getVariableExpenseComparison($this->getUser()->id, 1);

        $this->assertSame(3000, $result['largest_amount']);
    }

    /**
     * 固定支出と収入は外す。どちらも月のうち決まった日にまとめて記録される
     * ため、月の途中で前月と比べても使いすぎの目安にならない。
     */
    public function testVariableExpenseComparisonLeavesOutConstantCostAndIncome()
    {
        DB::table('activities')->truncate();

        $this->createActivity(ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE, date('Y-m-d'), -1000);
        $this->createActivity(ActivityCategoryItemTableSeeder::TYPE_CONSTANT_EXPENSE_CREDIT_DISABLE, date('Y-m-d'), -80000);
        $this->createActivity(ActivityCategoryItemTableSeeder::TYPE_VARIABLE_INCOME_CREDIT_DISABLE, date('Y-m-d'), 250000);
        $this->createActivity(ActivityCategoryItemTableSeeder::TYPE_CONSTANT_INCOME_CREDIT_DISABLE, date('Y-m-d'), 250000);

        $result = $this->activity->getVariableExpenseComparison($this->getUser()->id, 5);

        $this->assertSame(
            [ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE],
            array_column($result['groups'], 'activity_category_item_id')
        );
        $this->assertSame(1000, $result['total']['amount']);
    }

    /**
     * 並びは今月使った額の多い順。落とした小項目も合計には残す。
     */
    public function testVariableExpenseComparisonKeepsDroppedGroupsInTotal()
    {
        DB::table('activities')->truncate();

        $this->createActivity(ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE, date('Y-m-d'), -1000);
        $this->createActivity(ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_ENABLE, date('Y-m-d'), -3000);

        $result = $this->activity->getVariableExpenseComparison($this->getUser()->id, 1);

        $this->assertSame(
            [ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_ENABLE],
            array_column($result['groups'], 'activity_category_item_id')
        );

        // 棒は 1 本でも、合計は落とした小項目を含める。
        $this->assertSame(4000, $result['total']['amount']);

        // 棒が全部ではないことを画面が言えるように、絞る前の数も返す。
        $this->assertSame(2, $result['group_count']);
    }

    /**
     * 今月の記録がない小項目は棒を持てないので返さない。前月に使って
     * いた分は合計の差額に残る。
     */
    public function testVariableExpenseComparisonSkipsGroupWithoutCurrentRecord()
    {
        $group = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;
        $previous_month = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));

        DB::table('activities')->truncate();

        $this->createActivity($group, $previous_month . '-01', -2000);

        $result = $this->activity->getVariableExpenseComparison($this->getUser()->id, 5);

        $this->assertSame([], $result['groups']);
        $this->assertSame(0, $result['total']['amount']);
        $this->assertSame(-2000, $result['total']['difference']);
    }

    /**
     * 返金が上回って純額がプラスになった小項目は外す。棒の長さが負になり、
     * 支出の並びに混ぜると読めないため。
     */
    public function testVariableExpenseComparisonSkipsRefundedGroup()
    {
        $group = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;

        DB::table('activities')->truncate();

        $this->createActivity($group, date('Y-m-d'), -1000);
        $this->createActivity($group, date('Y-m-d'), 1500);

        $result = $this->activity->getVariableExpenseComparison($this->getUser()->id, 5);

        $this->assertSame([], $result['groups']);
        $this->assertSame(0, $result['total']['amount']);
    }

    /**
     * 比べる期間は前月比と同じ切り方をする。当月は今日まで、前月も同じ日数。
     */
    public function testVariableExpenseComparisonCutsBothPeriodsAtTheSameDay()
    {
        $previous_begin_date = date('Y-m-01', strtotime(date('Y-m-01') . ' -1 month'));
        $day = min((int) date('j'), (int) date('t', strtotime($previous_begin_date)));

        $result = $this->activity->getVariableExpenseComparison($this->getUser()->id, 5);

        $this->assertSame([
            'begin_date' => date('Y-m-01'),
            'end_date' => date('Y-m-d'),
            'previous_begin_date' => $previous_begin_date,
            'previous_end_date' => date('Y-m-', strtotime($previous_begin_date)) . sprintf('%02d', $day)
        ], $result['period']);
    }

    /**
     * 締め日を動かすと、今月も先月も同じ日で切る。今日まででしか比べられず、
     * 先月その先の 1 日で大きく使っていたかどうかが見えなかった (先月 12 日に
     * 3 万円使っていて、11 日まででは今月が下回り、12 日まででは上回った)。
     *
     * 先の日まで進めると、日付を先にして登録した予定の支出も入る。
     */
    public function testVariableExpenseComparisonCutsBothMonthsAtTheGivenDay()
    {
        $group = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;
        $previous_month = date('Y-m', strtotime(date('Y-m-01') . ' -1 month'));

        DB::table('activities')->truncate();

        $this->createActivity($group, date('Y-m-01'), -1000);
        $this->createActivity($group, date('Y-m-02'), -300);
        $this->createActivity($group, $previous_month . '-01', -2000);
        $this->createActivity($group, $previous_month . '-02', -500);

        $first = $this->activity->getVariableExpenseComparison($this->getUser()->id, 5, 1);

        $this->assertSame(date('Y-m-01'), $first['period']['end_date']);
        $this->assertSame($previous_month . '-01', $first['period']['previous_end_date']);
        $this->assertSame(1000, $first['total']['amount']);
        $this->assertSame(2000, $first['total']['previous_amount']);

        $second = $this->activity->getVariableExpenseComparison($this->getUser()->id, 5, 2);

        $this->assertSame(1300, $second['total']['amount']);
        $this->assertSame(2500, $second['total']['previous_amount']);
    }

    /**
     * 先月に同じ日が無ければ、先月は末日まで。今日で切るときと同じ丸め方で、
     * 3/31 に対する 2 月が 3/3 (2/31 の繰り上がり) まで伸びない。
     */
    public function testVariableExpenseComparisonRoundsGivenDayToPreviousMonthEnd()
    {
        $last_day = (int) date('t');
        $previous_begin_date = date('Y-m-01', strtotime(date('Y-m-01') . ' -1 month'));

        $result = $this->activity->getVariableExpenseComparison($this->getUser()->id, 5, $last_day);

        $this->assertSame(date('Y-m-t'), $result['period']['end_date']);
        $this->assertSame(
            date('Y-m-', strtotime($previous_begin_date)) . sprintf('%02d', min($last_day, (int) date('t', strtotime($previous_begin_date)))),
            $result['period']['previous_end_date']
        );
    }

    /**
     * 締め日に選べるのは今月の中だけ。前月へまたぐと比べる相手が前々月になり、
     * 末日の先は来月で記録の付けようがない。範囲は Service が返し、画面で
     * 日付を組み直さない (月の長さの扱いがずれる)。締め日を動かしても変わらない。
     */
    public function testVariableExpenseComparisonSelectsWithinCurrentMonth()
    {
        $expected = ['min' => date('Y-m-01'), 'max' => date('Y-m-t')];

        $today = $this->activity->getVariableExpenseComparison($this->getUser()->id, 5);
        $this->assertSame(date('Y-m-d'), $today['period']['end_date']);
        $this->assertSame($expected, $today['selectable_dates']);

        $first = $this->activity->getVariableExpenseComparison($this->getUser()->id, 5, 1);
        $this->assertSame($expected, $first['selectable_dates']);
    }

    /**
     * 比べる期間を決められない条件では空で返す。
     */
    public function testPreviousMonthSummaryReturnsEmptyForUncomparableCondition()
    {
        $empty = ['groups' => [], 'totals' => [], 'period' => [], 'cut_day' => null, 'month' => null];

        // 年月の形式ではない (「すべて」を選んだ場合)
        $this->assertSame($empty, $this->getPreviousMonthSummary('all'));

        // 日付範囲の片側だけ
        $this->assertSame($empty, $this->getRangeSummary('2025-03-01', null));
        $this->assertSame($empty, $this->getRangeSummary(null, '2025-03-07'));

        // 開始日が終了日より後
        $this->assertSame($empty, $this->getRangeSummary('2025-03-07', '2025-03-01'));

        // 1 か月より長い。1 か月ずらすと 2025-02-15〜2025-03-20 になり、
        // 元の範囲と 3/15〜3/20 が重なって同じ収支を 2 つの欄に数える。
        $this->assertSame($empty, $this->getRangeSummary('2025-03-15', '2025-04-20'));
        // ちょうど 1 か月の範囲は重ならないので比べる。
        $this->assertNotSame($empty, $this->getRangeSummary('2025-03-15', '2025-04-14'));
    }

    /**
     * 未来の月も比べる。並べるのは見ている月より前の月なので、決められない
     * 理由はない。先の日付で入れた予定の収支を前の月と見比べられる。
     */
    public function testPreviousMonthSummaryComparesFutureMonth()
    {
        $next_month = $this->monthBefore(-1);
        $group = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;

        $this->createActivity($group, $this->monthBefore(1) . '-05', -700);

        $result = $this->getPreviousMonthSummary($next_month, [], 2);

        $this->assertSame($this->monthBefore(1), $result['month']);
        $this->assertSame(-700, $result['groups'][$group]);
    }

    /**
     * 日付範囲は、その範囲を月単位でずらした期間と比べる。12/1〜12/7 なら
     * 11/1〜11/7。日数でずらすと、月の決まった日に起きる収支 (給与日など)
     * が欄ごとに違う位置へ来る。範囲の外の収支は混ぜない。
     */
    public function testRangeSummaryShiftsTheRangeByMonths()
    {
        $group = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;

        $this->createActivity($group, '2025-01-01', -100);
        $this->createActivity($group, '2025-01-07', -200);
        // 範囲の外。
        $this->createActivity($group, '2025-01-08', -9999);
        $this->createActivity($group, '2024-12-31', -9999);

        $result = $this->getRangeSummary('2025-03-01', '2025-03-07', 2);

        $this->assertSame([
            'begin_date' => '2025-03-01',
            'end_date' => '2025-03-07',
            'previous_begin_date' => '2025-01-01',
            'previous_end_date' => '2025-01-07'
        ], $result['period']);
        $this->assertSame(-300, $result['groups'][$group]);

        // 見出しは期間から作るので、月も今日で切った日も返さない。
        $this->assertNull($result['month']);
        $this->assertNull($result['cut_day']);
    }

    /**
     * 末日で終わる範囲は、ずらした先でも末日で終える。11/1〜11/30 を
     * 10/1〜10/30 にすると 31 日の収支が抜ける。同じ日がない月では末日に
     * 寄せる (3/30 に対する 2/28)。年をまたいでもずれない。
     */
    public function testRangeSummaryKeepsMonthEnds()
    {
        $this->assertSame(
            ['2025-10-01', '2025-10-31'],
            $this->previousRange('2025-11-01', '2025-11-30', 1)
        );
        $this->assertSame(
            ['2025-01-01', '2025-01-31'],
            $this->previousRange('2025-02-01', '2025-02-28', 1)
        );
        $this->assertSame(
            ['2025-02-28', '2025-02-28'],
            $this->previousRange('2025-03-30', '2025-03-30', 1)
        );
        $this->assertSame(
            ['2024-10-25', '2024-11-05'],
            $this->previousRange('2025-01-25', '2025-02-05', 3)
        );
        // 詳細検索は 0 なしの日付も通す。比べる前に形を揃えている。
        $this->assertSame(
            ['2025-02-01', '2025-02-07'],
            $this->previousRange('2025/3/1', '2025/3/7', 1)
        );
    }

    /**
     * 支出は符号を反転し、使った額が多いほど線が上に来るようにする。
     */
    public function testYearlyTrendDrawsExpenseUpward()
    {
        $this->prepareTrendFixture();

        $this->createActivity(ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE, '2020-05-01', -1000);
        $this->createActivity(ActivityCategoryItemTableSeeder::TYPE_VARIABLE_INCOME_CREDIT_DISABLE, '2020-05-01', 2000);

        $result = $this->getYearlyTrend(2020, 2020, YearlySummaryCondition::OUTPUT_TYPE_YEARLY);

        // 年単位のラベルは一度配列のキーにするため、数値文字列が int になる
        // (月単位の '2020/01' は数値ではないので文字列のまま)。
        $this->assertSame([2020], $result['labels']);
        $this->assertSame([
            ['name' => '変動支出', 'data' => [1000]],
            ['name' => '変動収入', 'data' => [2000]],
        ], $result['series']);
    }

    /**
     * 記録のない期間は 0 ではなく null にする。
     */
    public function testYearlyTrendUsesNullForPeriodWithoutRecord()
    {
        $this->prepareTrendFixture();

        $this->createActivity(ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE, '2020-05-01', -1000);
        $this->createActivity(ActivityCategoryItemTableSeeder::TYPE_VARIABLE_INCOME_CREDIT_DISABLE, '2021-05-01', 2000);

        $result = $this->getYearlyTrend(2020, 2021, YearlySummaryCondition::OUTPUT_TYPE_YEARLY);

        $this->assertSame([2020, 2021], $result['labels']);
        $this->assertSame([
            ['name' => '変動支出', 'data' => [1000, null]],
            ['name' => '変動収入', 'data' => [null, 2000]],
        ], $result['series']);
    }

    /**
     * 横軸の刻みは詳細検索の出力形式に従う。
     */
    public function testYearlyTrendFollowsOutputType()
    {
        $this->prepareTrendFixture();

        $group = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;
        $this->createActivity($group, '2020-01-15', -1000);
        $this->createActivity($group, '2020-03-15', -2000);

        // 月単位では記録のあった月だけを並べる。
        $result = $this->getYearlyTrend(2020, 2020, YearlySummaryCondition::OUTPUT_TYPE_MONTHLY);
        $this->assertSame(['2020/01', '2020/03'], $result['labels']);
        $this->assertSame([['name' => '変動支出', 'data' => [1000, 2000]]], $result['series']);

        // 年単位では 1 点にまとまる。
        $result = $this->getYearlyTrend(2020, 2020, YearlySummaryCondition::OUTPUT_TYPE_YEARLY);
        $this->assertSame([2020], $result['labels']);
        $this->assertSame([['name' => '変動支出', 'data' => [3000]]], $result['series']);
    }

    /**
     * 収支タイプを指定した場合は、その小項目だけを対象にする。
     */
    public function testYearlyTrendFiltersByBalanceType()
    {
        $this->prepareTrendFixture();

        $this->createActivity(ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE, '2020-05-01', -1000);
        $this->createActivity(ActivityCategoryItemTableSeeder::TYPE_VARIABLE_INCOME_CREDIT_DISABLE, '2020-05-01', 2000);

        $result = $this->getYearlyTrend(2020, 2020, YearlySummaryCondition::OUTPUT_TYPE_YEARLY, ActivityCategory::BALANCE_TYPE_EXPENSE);

        $this->assertSame([['name' => '変動支出', 'data' => [1000]]], $result['series']);
    }

    /**
     * 期間を決められない場合と、記録がない場合はグラフを描かない。
     */
    public function testYearlyTrendReturnsEmptyWithoutDrawableData()
    {
        $this->prepareTrendFixture();

        $this->createActivity(ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE, '2020-05-01', -1000);

        $empty = ['labels' => [], 'series' => []];

        // 開始が終了より後
        $this->assertSame($empty, $this->getYearlyTrend(2021, 2020, YearlySummaryCondition::OUTPUT_TYPE_YEARLY));

        // 年が指定されていない
        $this->assertSame($empty, $this->getYearlyTrend(null, null, YearlySummaryCondition::OUTPUT_TYPE_YEARLY));

        // 記録のない年
        $this->assertSame($empty, $this->getYearlyTrend(2019, 2019, YearlySummaryCondition::OUTPUT_TYPE_YEARLY));
    }

    /**
     * ランキングは上位だけを見る画面。件数を絞らないと順位が読めない。
     */
    public function testRankingsStopAtTheConditionLimit()
    {
        $group = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;

        DB::table('activities')->truncate();

        for ($i = 0; $i < 15; $i++) {
            $activity = $this->createActivity($group, date('Y-m-d'), -1000 - $i);
            $activity->location = 'LOCATION-' . $i;
            $activity->save();
        }

        $condition = new RankingCondition(['date_month' => date('Y-m')]);

        $this->assertSame(10, $condition->limit);
        $this->assertCount($condition->limit, $this->activity->getRankingByExpense($this->getUser()->id, $condition));
        $this->assertCount($condition->limit, $this->activity->getRankingByLocation($this->getUser()->id, $condition));
    }

    /**
     * 前月と見ている月に記録を作り、前月の額を返す。
     *
     * 前の期間: 変動支出 -1,000 / 固定支出 -1,000 / 変動収入 1,000
     * 対象の期間: 変動支出 -3,000 / 固定支出 -500 / 変動収入 2,000
     *
     * @return array
     */
    private function createComparisonFixture()
    {
        $month = $this->monthBefore(2);
        $previous_month = $this->monthBefore(3);

        $variable_expense = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;
        $constant_expense = ActivityCategoryItemTableSeeder::TYPE_CONSTANT_EXPENSE_CREDIT_DISABLE;
        $variable_income = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_INCOME_CREDIT_DISABLE;

        $this->createActivity($variable_expense, $previous_month . '-05', -1000);
        $this->createActivity($constant_expense, $previous_month . '-05', -1000);
        $this->createActivity($variable_income, $previous_month . '-05', 1000);

        $this->createActivity($variable_expense, $month . '-05', -3000);
        $this->createActivity($constant_expense, $month . '-05', -500);
        $this->createActivity($variable_income, $month . '-05', 2000);

        return $this->getPreviousMonthSummary($month);
    }

    /**
     * 年を指定して調べるため、初期データ (今日の日付で作られる) を消す。
     * あわせて、系列名で見分けられるよう小項目に別々の名前を付ける。
     */
    private function prepareTrendFixture()
    {
        DB::table('activities')->truncate();

        ActivityCategory::where('id', '=', ActivityCategoryTableSeeder::TYPE_VARIABLE_EXPENSE)
            ->update(['category_name' => '変動支出']);
        ActivityCategory::where('id', '=', ActivityCategoryTableSeeder::TYPE_VARIABLE_INCOME)
            ->update(['category_name' => '変動収入']);
    }

    /**
     * @param string $date_month 'all' など、年月以外も渡せる
     * @param array $fields 詳細検索の指定
     * @return array
     */
    /**
     * @param string|null $begin_date
     * @param string|null $end_date
     * @param int $months_ago
     * @return array
     */
    private function getRangeSummary($begin_date, $end_date, $months_ago = 1)
    {
        $condition = new MonthlySummaryCondition(['begin_date' => $begin_date, 'end_date' => $end_date]);

        return $this->activity->getPreviousMonthSummary($this->getUser()->id, $condition, $months_ago);
    }

    /**
     * @return array [previous_begin_date, previous_end_date]
     */
    private function previousRange($begin_date, $end_date, $months_ago)
    {
        $period = $this->getRangeSummary($begin_date, $end_date, $months_ago)['period'];

        return [$period['previous_begin_date'], $period['previous_end_date']];
    }

    private function getPreviousMonthSummary($date_month, array $fields = [], $months_ago = 1)
    {
        $condition = new MonthlySummaryCondition(['date_month' => $date_month] + $fields);

        return $this->activity->getPreviousMonthSummary($this->getUser()->id, $condition, $months_ago);
    }

    /**
     * @param int|null $begin_year
     * @param int|null $end_year
     * @param int $output_type
     * @param int|null $balance_type
     * @return array
     */
    private function getYearlyTrend($begin_year, $end_year, $output_type, $balance_type = null, $keyword = null)
    {
        $condition = new YearlyTrendCondition([
            'begin_year' => $begin_year,
            'end_year' => $end_year,
            'output_type' => $output_type,
            'balance_type' => $balance_type,
            'keyword' => $keyword,
        ]);

        return $this->activity->getYearlyTrend($this->getUser()->id, $condition);
    }

    /**
     * @param int $activity_category_item_id
     * @param string $activity_date
     * @param int $amount
     * @param int $credit_flag
     * @return Activity
     */
    private function createActivity($activity_category_item_id, $activity_date, $amount, $credit_flag = Activity::CREDIT_FLAG_UNUSE)
    {
        return Activity::create([
            'user_id' => $this->getUser()->id,
            'activity_date' => $activity_date,
            'activity_category_item_id' => $activity_category_item_id,
            'amount' => $amount,
            'credit_flag' => $credit_flag,
        ]);
    }

    /**
     * 当月は「今日まで」で期間を切るため、境界を確かめる比較は過去の月で行う。
     * 月初を基準にするのは、31 日に -1 month を足すと月が飛ぶため。
     *
     * @param int $months 負の数を渡すと先の月
     * @return string
     */
    private function monthBefore($months)
    {
        return date('Y-m', strtotime(date('Y-m-01') . ' ' . (-$months) . ' months'));
    }

    /**
     * @param string $date_month
     * @return string
     */
    private function lastDayOf($date_month)
    {
        return date('Y-m-t', strtotime($date_month . '-01'));
    }

    /**
     * ID は利用者が自由に送れるため、他人の収支を掴めてはいけない。
     */
    public function testUpdateRejectsOtherUsersActivity()
    {
        $other_user = $this->createOtherUser();
        $activity = $this->createActivity(
            ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE,
            date('Y-m-d'),
            -1000
        );

        $fields = [
            'activity_date' => date('Y-m-d'),
            'activity_category_item_id' => $activity->activity_category_item_id,
            'amount' => 99999,
        ];

        try {
            $this->activity->update($other_user->id, $activity->id, $fields);
            $this->fail('他人の収支レコードが更新できてしまった');

        } catch (ModelNotFoundException $e) {
            // 期待どおり
        }

        $this->assertSame(-1000, Activity::find($activity->id)->amount);
    }

    /**
     * 付け替え先の小項目も自分のものに限る。
     */
    public function testUpdateRejectsOtherUsersCategoryItem()
    {
        $user = $this->getUser();
        $other_user = $this->createOtherUser();
        $other_group = $this->createCategoryItemFor($other_user->id);

        $activity = $this->createActivity(
            ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE,
            date('Y-m-d'),
            -1000
        );

        $fields = [
            'activity_date' => date('Y-m-d'),
            'activity_category_item_id' => $other_group->id,
            'amount' => 1000,
        ];

        try {
            $this->activity->update($user->id, $activity->id, $fields);
            $this->fail('他人の小項目へ付け替えられてしまった');

        } catch (ModelNotFoundException $e) {
            // 期待どおり
        }

        $this->assertSame(
            ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE,
            Activity::find($activity->id)->activity_category_item_id
        );
    }

    /**
     * 自分のレコードはこれまでどおり更新できる。
     */
    public function testUpdateAcceptsOwnActivity()
    {
        $user = $this->getUser();
        $activity = $this->createActivity(
            ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE,
            date('Y-m-d'),
            -1000
        );

        $fields = [
            'activity_date' => date('Y-m-d'),
            'activity_category_item_id' => $activity->activity_category_item_id,
            'amount' => 2000,
        ];

        $this->assertTrue($this->activity->update($user->id, $activity->id, $fields));

        // 支出の小項目なので負に揃えられる。
        $this->assertSame(-2000, Activity::find($activity->id)->amount);
    }

    /**
     * 金額は整数だけを受け付ける。'1.5' は丸められ、'1e5' は 100000 と
     * 解釈されるため、どちらも入力した額と保存される額が食い違う。
     */
    public function testCreateVariableCostsRejectsNonIntegerAmount()
    {
        foreach (['1.5', '1e5', 'abc'] as $amount) {
            $before_count = Activity::count();

            $this->assertFalse(
                $this->activity->createVariableCosts($this->getUser()->id, $this->variableParams($amount)),
                sprintf('金額 %s が通ってしまった', $amount)
            );
            $this->assertSame($before_count, Activity::count());
        }
    }

    /**
     * amount カラム (int) の範囲を超える額は、保存時の例外ではなく
     * 検証で弾く。
     */
    public function testCreateVariableCostsRejectsOutOfRangeAmount()
    {
        $before_count = Activity::count();

        $this->assertFalse(
            $this->activity->createVariableCosts($this->getUser()->id, $this->variableParams('3000000000'))
        );
        $this->assertSame($before_count, Activity::count());

        // 上限ちょうどは通す。
        $this->assertTrue(
            $this->activity->createVariableCosts($this->getUser()->id, $this->variableParams('2147483647'))
        );
    }

    /**
     * 検索語の '%' と '_' は LIKE のワイルドカードとしてではなく、
     * 文字そのものとして扱う。
     */
    public function testKeywordSearchTreatsWildcardsAsLiterals()
    {
        $group_id = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;

        $this->createActivity($group_id, date('Y-m-d'), -100)->update(['location' => 'ABPROBE']);
        $this->createActivity($group_id, date('Y-m-d'), -200)->update(['location' => 'A_PROBE']);

        // '_' が 1 文字ワイルドカードとして効いていた頃は 2 件に一致した。
        $this->assertSame(['A_PROBE'], $this->searchLocations('A_PROBE'));

        // '%' だけの検索で全件が出ていた。
        $this->assertSame([], $this->searchLocations('%'));
    }

    /**
     * 金額の範囲は符号を外した額で比べる。支出は DB 上マイナスなので、符号の
     * まま比べると「1,000 〜 2,000 円」で支出が 1 件も当たらない。境界の額は
     * 両端とも含む。
     */
    public function testDailyPaginateFiltersByAbsoluteAmountRange()
    {
        $expense = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;
        $income = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_INCOME_CREDIT_DISABLE;
        $date = $this->monthBefore(3) . '-01';

        foreach ([-999, -1000, -2000, -2001] as $amount) {
            $this->createActivity($expense, $date, $amount)->update(['location' => 'AMOUNT' . $amount]);
        }

        $this->createActivity($income, $date, 1500)->update(['location' => 'AMOUNT1500']);

        $search = function(array $fields) use ($date) {
            $condition = new DailyPaginateCondition($fields + ['date_month' => substr($date, 0, 7)]);
            $locations = [];

            foreach ($this->activity->getDailyPaginate($this->getUser()->id, $condition) as $activity) {
                $locations[] = $activity->location;
            }

            sort($locations);

            return $locations;
        };

        $this->assertSame(
            ['AMOUNT-1000', 'AMOUNT-2000', 'AMOUNT1500'],
            $search(['min_amount' => '1000', 'max_amount' => '2000'])
        );

        // 片側だけの指定も効く。
        $this->assertSame(['AMOUNT-2000', 'AMOUNT-2001'], $search(['min_amount' => '2000']));
        $this->assertSame(['AMOUNT-1000', 'AMOUNT-999'], $search(['max_amount' => '1000']));

        // 合計も絞った行だけで出す。一覧と合計が別の範囲を見ていると数字が合わない。
        $condition = new DailyPaginateCondition([
            'date_month' => substr($date, 0, 7),
            'min_amount' => '1000',
            'max_amount' => '2000',
        ]);
        $this->assertEquals(-1500, $this->activity->getDailyPaginate($this->getUser()->id, $condition)->total_amount);
    }

    /**
     * output_type を渡さないときの刻みは、推移グラフと同じ月単位にする。
     * 片方だけ年単位だと、同じ検索条件で表とグラフの目盛りがずれる。
     */
    public function testYearlySummaryGroupsByMonthByDefault()
    {
        $year = (int) date('Y');

        $summary = $this->getYearlySummary($year, $year, null);
        $trend = $this->getYearlyTrend($year, $year, null);

        $this->assertSame(array_keys($summary['data']), array_values($trend['labels']));
        $this->assertMatchesRegularExpression('#\A\d{4}/\d{2}\z#', array_key_first($summary['data']));
    }

    /**
     * 開始年が終了年より後の範囲は、推移グラフと同じく空で返す。
     */
    public function testYearlySummaryReturnsNothingForReversedRange()
    {
        $year = (int) date('Y');

        $summary = $this->getYearlySummary($year, $year - 1, YearlySummaryCondition::OUTPUT_TYPE_YEARLY);

        $this->assertSame([], $summary['data']);
        $this->assertSame([], $this->getYearlyTrend($year, $year - 1, YearlySummaryCondition::OUTPUT_TYPE_YEARLY)['labels']);
    }

    /**
     * 年が数値でないときも、日付にならない文字列を組み立てずに空で返す。
     */
    public function testYearlySummaryReturnsNothingForNonNumericYear()
    {
        $summary = $this->getYearlySummary('abc', 'def', YearlySummaryCondition::OUTPUT_TYPE_YEARLY);

        $this->assertSame([], $summary['data']);
    }

    /**
     * 年別集計のキーワードは、帯の検索や日別集計と同じく場所と用途の両方に
     * 当たる。集計表と推移グラフで当たり方が違うと、同じ検索条件で表とグラフに
     * 別の小項目が並ぶ。
     */
    public function testYearlySummaryFiltersByKeyword()
    {
        $this->prepareTrendFixture();

        $year = (int) date('Y');
        $expense = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;
        $income = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_INCOME_CREDIT_DISABLE;

        // 場所で当たる行、用途で当たる行、当たらない行。
        $this->createActivity($expense, date('Y-m-d'), -100)->update(['location' => 'PROBE 商店']);
        $this->createActivity($income, date('Y-m-d'), 200)->update(['content' => 'PROBE の払い戻し']);
        $this->createActivity($expense, date('Y-m-d'), -400)->update(['location' => '別の店']);

        $summary = $this->getYearlySummary($year, $year, YearlySummaryCondition::OUTPUT_TYPE_YEARLY, 'PROBE');

        $this->assertSame(-100, (int) $summary['footers']['yearly_total_expense_amount']);
        $this->assertSame(200, (int) $summary['footers']['yearly_total_income_amount']);

        // 推移グラフも同じ行を見ていること。支出は符号を反転して返る。
        $trend = $this->getYearlyTrend($year, $year, YearlySummaryCondition::OUTPUT_TYPE_YEARLY, null, 'PROBE');
        $amounts = array_merge(...array_map(fn ($series) => $series['data'], $trend['series']));

        $this->assertSame([100, 200], $amounts);
    }

    /**
     * キーワードの '%' と '_' は文字として扱う。日別集計と同じ逃がし方を
     * 通っていないと、'%' だけで全件が対象になる。
     */
    public function testYearlySummaryKeywordTreatsWildcardsAsLiterals()
    {
        $this->prepareTrendFixture();

        $year = (int) date('Y');
        $expense = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;

        $this->createActivity($expense, date('Y-m-d'), -100)->update(['location' => 'ABPROBE']);
        $this->createActivity($expense, date('Y-m-d'), -200)->update(['location' => 'A_PROBE']);

        $summary = $this->getYearlySummary($year, $year, YearlySummaryCondition::OUTPUT_TYPE_YEARLY, 'A_PROBE');
        $this->assertSame(-200, (int) $summary['footers']['yearly_total_expense_amount']);

        $summary = $this->getYearlySummary($year, $year, YearlySummaryCondition::OUTPUT_TYPE_YEARLY, '%');
        $this->assertSame([], $summary['data']);
    }

    /**
     * 先の日付で登録した収支は「最近の収支履歴」に出さない。家賃や給与を
     * 翌月分まで先に入れると、それが常に先頭を占め、今記録したものが
     * 数件の枠から押し出されていた。
     */
    public function testHistoriesExcludeFutureActivities()
    {
        DB::table('activities')->truncate();

        $group_id = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;
        $tomorrow = date('Y-m-d', strtotime('+1 day'));

        $this->createActivity($group_id, $tomorrow, -100);
        $this->createActivity($group_id, date('Y-m-d'), -200);

        $histories = $this->activity->getHistories($this->getUser()->id, GadgetController::ACTIVITY_HISTORY_LIMIT);

        $this->assertSame([date('Y-m-d')], $histories->pluck('activity_date')->all());
    }

    /**
     * 同じ日の収支は、後から登録したものを先に出す。「最近の」履歴なので、
     * 今記録したものが同じ日の古い行に押されて枠から外れてはいけない。
     *
     * 今の実行計画では、id での並べ替えを外してもこのテストは通る
     * (activity_date の索引を逆にたどると、同じ日は id の降順で出てくる)。
     * 守っているのは向きのほうで、id を昇順にしたり登録の新しさと関係の
     * ない列で並べたりすると落ちる。
     */
    public function testHistoriesShowLatestRegisteredFirstWithinSameDay()
    {
        DB::table('activities')->truncate();

        $group_id = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;
        $limit = GadgetController::ACTIVITY_HISTORY_LIMIT;
        $ids = [];

        // 枠より 1 件多く、すべて同じ日に作る。
        for ($i = 0; $i <= $limit; $i++) {
            $ids[] = $this->createActivity($group_id, date('Y-m-d'), -100 - $i)->id;
        }

        $histories = $this->activity->getHistories($this->getUser()->id, $limit);

        // 最初に作った 1 件だけが枠から外れる。
        $this->assertSame(array_slice(array_reverse($ids), 0, $limit), $histories->pluck('id')->all());
    }

    /**
     * 前月・翌月のボタンは記録のある月の間だけを動く。画面のセレクトは記録の
     * ある月しか選択肢に持たないため、暦の上での隣を返すと、選択が「未指定」
     * へ落ちたまま別の月の集計が出る。
     *
     * 端では null。ここで「未指定」の行 ('all') を数に入れると、当月から
     * 翌月へ進めてしまう ('all' は文字列として年月より大きい)。
     */
    public function testAdjacentMonthsSkipMonthsWithoutRecord()
    {
        DB::table('activities')->truncate();

        $group = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;

        $this->createActivity($group, $this->monthBefore(1) . '-05', -100);
        $this->createActivity($group, $this->monthBefore(4) . '-05', -100);

        $month_list = $this->activity->getMonthList($this->getUser()->id, true);

        $this->assertSame(
            ['previous' => $this->monthBefore(4), 'next' => null],
            $this->activity->getAdjacentMonths($month_list, $this->monthBefore(1))
        );

        $this->assertSame(
            ['previous' => null, 'next' => $this->monthBefore(1)],
            $this->activity->getAdjacentMonths($month_list, $this->monthBefore(4))
        );
    }

    /**
     * 固定収支の入力画面の月は、最も古い記録から翌月まで途切れずに並ぶ。
     *
     * 記録のある月だけに絞ると、まだ入力していない月を開けない。以前は
     * 最も新しい記録の月で打ち切って翌月だけを足していたため、入力を空けた
     * 月と当月が選択肢から抜け、前月・翌月のボタンもそこを飛び越えた。
     */
    public function testConstantCostMonthlyListHasNoGapUpToNextMonth()
    {
        DB::table('activities')->truncate();

        $this->createActivity(
            ActivityCategoryItemTableSeeder::TYPE_CONSTANT_EXPENSE_CREDIT_DISABLE,
            $this->monthBefore(3) . '-05',
            -1000
        );

        $month_list = $this->activity->getConstantCostMonthlyList($this->getUser()->id);

        $this->assertSame(
            [
                $this->monthBefore(-1),
                $this->monthBefore(0),
                $this->monthBefore(1),
                $this->monthBefore(2),
                $this->monthBefore(3),
            ],
            array_keys($month_list)
        );

        // 記録のない当月からも、暦の上での隣へ 1 か月ずつ動く。
        $this->assertSame(
            ['previous' => $this->monthBefore(1), 'next' => $this->monthBefore(-1)],
            $this->activity->getAdjacentMonths($month_list, $this->monthBefore(0))
        );
    }

    /**
     * 翌月より先に記録があれば、そこまで延ばす。並びは降順のまま。
     *
     * 以前は翌月を無条件に先頭へ足しており、翌月だけが順を外れていた。
     * getAdjacentMonths は降順を前提にしているので、当月の「翌月」が
     * 3 か月先を指してしまう。
     */
    public function testConstantCostMonthlyListStaysDescendingWithFutureRecord()
    {
        DB::table('activities')->truncate();

        $this->createActivity(
            ActivityCategoryItemTableSeeder::TYPE_CONSTANT_EXPENSE_CREDIT_DISABLE,
            $this->monthBefore(-3) . '-05',
            -1000
        );

        $month_list = $this->activity->getConstantCostMonthlyList($this->getUser()->id);

        $this->assertSame(
            [
                $this->monthBefore(-3),
                $this->monthBefore(-2),
                $this->monthBefore(-1),
                $this->monthBefore(0),
            ],
            array_keys($month_list)
        );

        $this->assertSame(
            ['previous' => null, 'next' => $this->monthBefore(-1)],
            $this->activity->getAdjacentMonths($month_list, $this->monthBefore(0))
        );
    }

    /**
     * 記録が 1 件もなくても当月と翌月は選べる。変動収支の記録は数えない。
     */
    public function testConstantCostMonthlyListWithoutRecord()
    {
        DB::table('activities')->truncate();

        $this->createActivity(
            ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE,
            $this->monthBefore(5) . '-05',
            -100
        );

        $this->assertSame(
            [$this->monthBefore(-1) => str_replace('-', '/', $this->monthBefore(-1)), $this->monthBefore(0) => date('Y/m')],
            $this->activity->getConstantCostMonthlyList($this->getUser()->id)
        );
    }

    /**
     * 画面の既定は当月で、そこにまだ記録がないことがある。その月からでも
     * 前後の最も近い月へ動けること。
     */
    public function testAdjacentMonthsWorkFromMonthWithoutRecord()
    {
        DB::table('activities')->truncate();

        $group = ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE;

        $this->createActivity($group, $this->monthBefore(1) . '-05', -100);
        $this->createActivity($group, $this->monthBefore(4) . '-05', -100);

        $month_list = $this->activity->getMonthList($this->getUser()->id, true);

        $this->assertSame(
            ['previous' => $this->monthBefore(4), 'next' => $this->monthBefore(1)],
            $this->activity->getAdjacentMonths($month_list, $this->monthBefore(2))
        );
    }

    /**
     * 「未指定」や日付範囲での絞り込みは特定の月を指さないため、前後もない。
     */
    public function testAdjacentMonthsHaveNoDirectionWithoutMonth()
    {
        DB::table('activities')->truncate();

        $this->createActivity(
            ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE,
            $this->monthBefore(1) . '-05',
            -100
        );

        $month_list = $this->activity->getMonthList($this->getUser()->id, true);
        $expected = ['previous' => null, 'next' => null];

        $this->assertSame($expected, $this->activity->getAdjacentMonths($month_list, 'all'));
        $this->assertSame($expected, $this->activity->getAdjacentMonths($month_list, ''));
    }

    /**
     * @param string $amount
     * @return array
     */
    private function variableParams($amount)
    {
        return [
            'activity_date' => [date('Y-m-d')],
            'activity_category_item_id' => [ActivityCategoryItemTableSeeder::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE],
            'amount' => [$amount],
            'location' => [''],
            'content' => [''],
        ];
    }

    /**
     * @param string $keyword
     * @return array 一致した場所の一覧
     */
    private function searchLocations($keyword)
    {
        $condition = new DailyPaginateCondition(['keyword' => $keyword]);
        $paginate = $this->activity->getDailyPaginate($this->getUser()->id, $condition);

        $locations = [];

        foreach ($paginate as $activity) {
            $locations[] = $activity->location;
        }

        sort($locations);

        return $locations;
    }

    /**
     * @param int|string|null $begin_year
     * @param int|string|null $end_year
     * @param int|null $output_type
     * @return array
     */
    private function getYearlySummary($begin_year, $end_year, $output_type, $keyword = null)
    {
        $condition = new YearlySummaryCondition([
            'begin_year' => $begin_year,
            'end_year' => $end_year,
            'output_type' => $output_type,
            'keyword' => $keyword,
        ]);

        return $this->activity->getYearlySummary($this->getUser()->id, $condition);
    }

    /**
     * @return User
     */
    private function createOtherUser()
    {
        return User::create([
            'email' => 'other@monelytics.me',
            'password' => 'dummy',
            'nickname' => 'other',
            'type' => User::TYPE_GENERAL,
        ]);
    }

    /**
     * @param int $user_id
     * @return ActivityCategoryItem
     */
    private function createCategoryItemFor($user_id)
    {
        return ActivityCategoryItem::create([
            'activity_category_id' => ActivityCategoryTableSeeder::TYPE_VARIABLE_EXPENSE,
            'user_id' => $user_id,
            'item_name' => 'other',
            'credit_flag' => ActivityCategoryItem::CREDIT_FLAG_DISABLE,
            'sort_order' => 1,
        ]);
    }
}
