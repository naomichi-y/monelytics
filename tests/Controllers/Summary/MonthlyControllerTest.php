<?php
namespace Tests\Controllers\Summary;

use App\Models\Activity;
use App\Models\ActivityCategory;
use Tests\TestCase;

class MonthlyControllerTest extends TestCase {
    public function testIndex()
    {
        $this->assertUserOnlyContent('GET', '/summary/monthly');
    }

    public function testCondition()
    {
        $this->assertUserOnlyContent('GET', '/summary/monthly/condition');
    }

    public function testReport()
    {
        $this->assertUserOnlyContent('GET', '/summary/monthly/report');
    }

    /**
     * 金額の列は 3 か月前から見ている月までの 4 つを月の名前で出す。見ている
     * 月は現金とクレジットに分けない。
     */
    public function testReportShowsThreeMonthsByName()
    {
        $month = date('Y-m', strtotime(date('Y-m-01') . ' -4 months'));
        $labels = array_map(
            fn($months) => (int) date('n', strtotime($month . '-01 -' . $months . ' months')) . '月',
            [3, 2, 1, 0]
        );

        $this->login();
        $html = $this->call('GET', '/summary/monthly/report', ['date_month' => $month])
            ->assertOk()
            ->getContent();

        preg_match('#<thead>(.*?)</thead>#s', $html, $matches);
        $headings = array_map(
            fn($heading) => trim(strip_tags($heading)),
            preg_match_all('#<th[^>]*>(.*?)</th>#s', $matches[1], $cells) ? $cells[1] : []
        );

        $this->assertSame(array_merge(['収支タイプ', '大項目', '小項目'], $labels), $headings);
        $this->assertStringNotContainsString('現金収支額', $html);
        $this->assertStringNotContainsString('クレジット収支額', $html);

        // 当月は「今月」。
        $html = $this->call('GET', '/summary/monthly/report', ['date_month' => date('Y-m')])->getContent();
        $this->assertMatchesRegularExpression('#<th class="text-center">今月</th>#', $html);
    }

    /**
     * 今日で切った期間は表の下に 1 度だけ、日付で書く (9/1〜9/6・10/1〜10/6)。
     * 見出しごとに「N日まで」と添えると、同じ文言が 3 列続く。
     */
    public function testCutDayIsNotedOnceBelowTheTable()
    {
        $this->login();
        $html = $this->call('GET', '/summary/monthly/report', ['date_month' => date('Y-m')])->getContent();

        preg_match('#<thead>(.*?)</thead>#s', $html, $matches);
        $this->assertStringNotContainsString('日まで', $matches[1]);

        $cut = [];

        foreach ([3, 2, 1] as $months) {
            $begin = strtotime(date('Y-m-01') . ' -' . $months . ' months');
            $day = min((int) date('j'), (int) date('t', $begin));

            if ($day < (int) date('t', $begin)) {
                $month = (int) date('n', $begin);
                $cut[] = $day === 1 ? $month . '/1' : $month . '/1〜' . $month . '/' . $day;
            }
        }

        if (!$cut) {
            // 月末に走らせると、どの月も丸ごとになって書くことがない。
            $this->assertStringNotContainsString('cut-day-note', $html);
            return;
        }

        $expected = implode('・', $cut);

        $this->assertSame(1, substr_count($html, 'cut-day-note'));
        $this->assertStringContainsString($expected . ' の額です。', $html);
        $this->assertGreaterThan(strpos($html, '</table>'), strpos($html, 'cut-day-note'), '表の下にない');
    }

    /**
     * 日付範囲でも 4 つの期間を並べる。範囲を月単位でずらした期間で、
     * 見出しには期間そのものを書く。
     */
    public function testReportWithDateRangeShowsFourShiftedRanges()
    {
        $this->login();
        $html = $this->call('GET', '/summary/monthly/report', [
            'begin_date' => '2025/03/01',
            'end_date' => '2025/03/07',
        ])->assertOk()->getContent();

        $this->assertSame(
            ['収支タイプ', '大項目', '小項目', '12/1〜12/7', '1/1〜1/7', '2/1〜2/7', '3/1〜3/7'],
            $this->headingsOf($html)
        );

        preg_match('#<tfoot>(.*?)</tfoot>#s', $html, $matches);
        $this->assertSame(12, substr_count($matches[1], '<td'));
    }

    /**
     * 1 か月より長い範囲は、ずらすと元の範囲と重なるので比べない。見出しを
     * 書けない空の列は出さず、金額は 1 列。合計の行も同じ列数で閉じる。
     * 「期間合計」と書くのは、範囲の両端が揃っていない「未指定」などだけ。
     */
    public function testReportWithLongDateRangeHasOnlyOneAmountColumn()
    {
        $this->login();
        $html = $this->call('GET', '/summary/monthly/report', [
            'begin_date' => '2025/03/15',
            'end_date' => '2025/04/20',
        ])->assertOk()->getContent();

        $this->assertSame(['収支タイプ', '大項目', '小項目', '3/15〜4/20'], $this->headingsOf($html));

        preg_match('#<tfoot>(.*?)</tfoot>#s', $html, $matches);
        $this->assertSame(3, substr_count($matches[1], '<td'));

        $html = $this->call('GET', '/summary/monthly/report', ['date_month' => 'all'])->getContent();
        $this->assertSame(['収支タイプ', '大項目', '小項目', '期間合計'], $this->headingsOf($html));
    }

    /**
     * @param string $html
     * @return array 見出しの行の文字 (日の注記を含む)
     */
    private function headingsOf($html)
    {
        preg_match('#<thead>(.*?)</thead>#s', $html, $matches);

        return array_map(
            fn($heading) => trim(strip_tags($heading)),
            preg_match_all('#<th[^>]*>(.*?)</th>#s', $matches[1], $cells) ? $cells[1] : []
        );
    }

    /**
     * 変動収支の小項目が 1 つも無く、固定収支だけがある利用者の集計表。
     *
     * 件数の 0 がそのまま rowspan に入っていた。HTML の rowspan="0" は
     * 「行グループの終わりまで」なので、「変動収支」の見出しが後ろの
     * 固定収支の行まで伸び、その行の列が 1 つずつ右へずれる。「-」の行は
     * </tr> も閉じていなかった。
     */
    public function testReportWithoutVariableItemsKeepsTheTableShape()
    {
        ActivityCategory::where('cost_type', ActivityCategory::COST_TYPE_VARIABLE)
            ->get()
            ->each(fn($activity_category) => $activity_category->delete());

        $this->login();
        $html = $this->call('GET', '/summary/monthly/report', ['date_month' => date('Y-m')])
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('rowspan="0"', $html);
        $this->assertSame(substr_count($html, '<tr>'), substr_count($html, '</tr>'), '行が閉じていない');
        // 表そのものが出ていること。出ていなければ上の 2 つは何も見ていない。
        $this->assertStringContainsString('固定収支', $html);
    }

    public function testCalendar()
    {
        $this->assertUserOnlyContent('GET', '/summary/monthly/calendar');
    }

    public function testPieChart()
    {
        $this->assertUserOnlyContent('GET', '/summary/monthly/pie-chart');
    }

    public function testPieChartData()
    {
        $this->assertUserOnlyContent('GET', '/summary/monthly/pie-chart-data');
    }

    /**
     * 大項目名は利用者の入力。text/html で返していたころは、この URL を
     * 直接開くと名前に入れたタグがそのまま解釈された。
     */
    public function testPieChartDataIsServedAsJson()
    {
        ActivityCategory::where('id', 1)->update(['category_name' => '<img src=x onerror=alert(1)>']);

        $this->login();
        $this->call('GET', '/summary/monthly/pie-chart-data', ['balance_type' => ActivityCategory::BALANCE_TYPE_EXPENSE, 'date_month' => date('Y-m')])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonFragment(['name' => '<img src=x onerror=alert(1)>']);
    }

    public function testRanking()
    {
        $this->assertUserOnlyContent('GET', '/summary/monthly/ranking');
    }

    /**
     * 日別集計へのリンクは、クリックした先でも条件が読める形にする。
     *
     * 区切りを '&amp;' で組み立てると HTML への逃がしと二重になり、2 つ目
     * 以降のパラメータ名が amp;xxx になって読み捨てられる。
     */
    public function testLinksKeepQueryParameters()
    {
        $this->login();

        // カレンダーは 0 円をリンクにしない。初期データは支出と収入が同額で
        // 今日の合計が 0 になるため、差が出るよう支出を 1 件足す。
        Activity::create([
            'user_id' => 1,
            'activity_date' => date('Y-m-d'),
            'activity_category_item_id' => 1,
            'amount' => -500,
            'credit_flag' => Activity::CREDIT_FLAG_UNUSE,
            'special_flag' => Activity::SPECIAL_FLAG_UNUSE
        ]);

        $targets = [
            '/summary/monthly/report' => [
                'date_month' => date('Y-m'),
                'begin_date' => date('Y-m-01'),
                'end_date' => date('Y-m-d'),
            ],
            '/summary/monthly/calendar' => [
                'date_month' => date('Y-m'),
            ],
        ];

        foreach ($targets as $uri => $parameters) {
            $content = $this->call('GET', $uri, $parameters)->getContent();

            $this->assertStringNotContainsString('&amp;amp;', $content, $uri);

            $this->assertArrayHasKey('end_date', $this->firstDailyLinkQuery($content), $uri);
        }

        $this->logout();
    }

    /**
     * 日別集計への最初のリンクを、ブラウザが送るクエリとして読み直す。
     *
     * @param string $content
     * @return array
     */
    private function firstDailyLinkQuery($content)
    {
        $this->assertSame(1, preg_match('/href="([^"]*summary\/daily[^"]*)"/', $content, $matches), '日別集計へのリンクがない');

        parse_str((string) parse_url(html_entity_decode($matches[1]), PHP_URL_QUERY), $query);

        return $query;
    }
}
