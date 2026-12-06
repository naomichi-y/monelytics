<?php
namespace Tests\Http;

use Html;

use Tests\TestCase;

class MacrosTest extends TestCase {
    /**
     * 月別集計の見出しは「前月」「前々月」ではなく月そのもので出す。前々月は
     * 読んで一瞬どの月か迷う。当月だけは「今月」。月は先頭の 0 を落とす。
     */
    public function testMonthLabel()
    {
        $this->assertSame('今月', Html::monthLabel(date('Y-m')));
        $this->assertSame('3月', Html::monthLabel('2026-03'));
        $this->assertSame('10月', Html::monthLabel('2025-10'));

        // 1 つの月を指さないとき (日付範囲・「未指定」) は呼び出し側が別の見出しを出す。
        $this->assertNull(Html::monthLabel(null));
        $this->assertNull(Html::monthLabel('all'));
    }

    /**
     * 日付範囲で比べる欄の見出し。年は省き、1 日だけなら範囲にしない。
     */
    public function testShortDateRange()
    {
        $this->assertSame('11/1〜11/7', Html::shortDateRange('2026-11-01', '2026-11-07'));
        $this->assertSame('12/25〜1/5', Html::shortDateRange('2025-12-25', '2026-01-05'));
        $this->assertSame('2/28', Html::shortDateRange('2025-02-28', '2025-02-28'));
        $this->assertNull(Html::shortDateRange(null, '2025-02-28'));
    }

    /**
     * 前月からの増減は矢印で出す。向きは額の大きさ、色は家計にとっての
     * 良し悪し。支出が増えたら上向きの赤、収入が増えたら上向きの緑。
     *
     * ▲▼ は使わない。日本の会計表記では ▲ が負の数を指し、支出の行で
     * 「増えた」が負の印に読まれる (@see testComparisonAmountShowsDirection)。
     */
    public function testChangeIcon()
    {
        $expense = \App\Models\ActivityCategory::BALANCE_TYPE_EXPENSE;
        $income = \App\Models\ActivityCategory::BALANCE_TYPE_INCOME;

        $markup = Html::changeIcon(['difference' => 1600, 'balance_type' => $expense]);
        $this->assertStringContainsString('bi-arrow-up', $markup);
        $this->assertStringContainsString('change-bad', $markup);
        $this->assertStringContainsString('title="前月より +1,600 円"', $markup);
        $this->assertStringContainsString('前月より増', $markup);

        $markup = Html::changeIcon(['difference' => -900, 'balance_type' => $expense]);
        $this->assertStringContainsString('bi-arrow-down', $markup);
        $this->assertStringContainsString('change-good', $markup);
        $this->assertStringContainsString('title="前月より -900 円"', $markup);

        $this->assertStringContainsString('change-good', Html::changeIcon(['difference' => 1, 'balance_type' => $income]));
        $this->assertStringContainsString('change-bad', Html::changeIcon(['difference' => -1, 'balance_type' => $income]));

        // 同額と、比べる相手がないときは何も出さない。
        $this->assertSame('', Html::changeIcon(['difference' => 0, 'balance_type' => $expense]));
        $this->assertSame('', Html::changeIcon(null));

        foreach ([1600, -900] as $difference) {
            $markup = Html::changeIcon(['difference' => $difference, 'balance_type' => $expense]);
            $this->assertStringNotContainsString('▲', $markup);
            $this->assertStringNotContainsString('▼', $markup);
        }
    }

    /**
     * 区切りの '&' は Html::link が一度だけ逃がす。'&amp;' を渡して二重に
     * なると、2 つ目以降のパラメータ名が amp;xxx になって読み捨てられる。
     */
    public function testLinkWithQueryStringEscapesAmpersandOnce()
    {
        $markup = Html::linkWithQueryString('/summary/daily', [
            'begin_date' => '2026-09-01',
            'end_date' => '2026-09-30',
        ], 'link');

        $this->assertStringNotContainsString('&amp;amp;', $markup);

        $this->assertSame([
            'begin_date' => '2026-09-01',
            'end_date' => '2026-09-30',
        ], $this->queryOf($markup));
    }

    /**
     * すでにクエリを持つ URL には '&' で継ぎ足す。
     */
    public function testLinkWithQueryStringAppendsToExistingQuery()
    {
        $markup = Html::linkWithQueryString('/summary/daily?date_month=2026-09', [
            'credit_flag' => 0,
        ], 'link');

        $this->assertSame([
            'date_month' => '2026-09',
            'credit_flag' => '0',
        ], $this->queryOf($markup));
    }

    /**
     * 配列のパラメータも、受け取り側で配列として読める形にする。
     */
    public function testLinkWithQueryStringKeepsArrayParameter()
    {
        $markup = Html::linkWithQueryString('/summary/daily', [
            'activity_category_item_id' => [1, 2],
        ], 'link');

        $this->assertSame([
            'activity_category_item_id' => ['1', '2'],
        ], $this->queryOf($markup));
    }

    public function testAssetVersionAppendsModifiedTime()
    {
        $path = 'assets/css/style.css';

        $this->assertSame($path . '?v=' . filemtime(public_path($path)), Html::assetVersion($path));
    }

    public function testAssetVersionKeepsMissingFileUntouched()
    {
        $path = 'assets/css/does-not-exist.css';

        $this->assertSame($path, Html::assetVersion($path));
    }

    /**
     * 数字と単位の間は半角空白 1 つ。詰めると桁の並びに単位が食い込む。
     * 0 のときはリンクにしない。押しても絞り込みの結果は空で、開く意味がない。
     */
    public function testAmountLinkSeparatesUnitAndDropsZeroLink()
    {
        $link = fn($text) => '<a href="/summary/daily">' . $text . '</a>';

        $this->assertSame(
            '<span class="money"><a href="/summary/daily">1,200</a> <span class="unit">円</span></span>',
            Html::amountLink(1200, $link)
        );

        $this->assertSame(
            '<span class="money">0 <span class="unit">円</span></span>',
            Html::amountLink(0, $link)
        );
    }

    /**
     * 前月比は率ではなく額で出す。元が小さい小項目は率が跳ね上がり、
     * 額の大きい小項目より目立ってしまうため。
     *
     * 支出は増えたときに正となるよう符号を揃えて渡されるため、+ は
     * 金額が負の行でも「増えた」を意味する。▲▼ を使わないのは、日本の
     * 会計表記で ▲ が負の数を指すためで、支出欄で意味が逆に読まれるのを
     * 避ける。
     */
    public function testComparisonAmountShowsDirection()
    {
        $this->assertSame('+1,600', Html::comparisonAmount(1600));
        $this->assertSame('-900', Html::comparisonAmount(-900));
        $this->assertSame('±0', Html::comparisonAmount(0));
    }

    /**
     * 検索条件は <script> の中へ書き出される。引用符しか潰していなかった頃は、
     * 引用符を含まない '</script>...' が素通りして script 要素を閉じ、クエリ
     * 文字列を仕込んだ URL を踏ませるだけで任意のスクリプトが動いた。
     */
    public function testEncodeJsJsonValueClosesNoScriptTag()
    {
        $payload = '</script><img src=x onerror=alert(1)>';

        request()->merge(['keyword' => $payload]);
        $markup = Html::encodeJsJsonValue('keyword');

        $this->assertStringNotContainsString('<', $markup);
        $this->assertStringNotContainsString('>', $markup);

        // 逃がしても、受け取る側に届く値は元のまま。
        $this->assertSame($payload, json_decode($markup));
    }

    /**
     * 型ごとに、JS の値として読める形で書き出す。数値として 'abc' を書けば
     * 構文誤りになり、その画面の JS が丸ごと動かなくなる。
     */
    public function testEncodeJsJsonValueKeepsTheRequestedType()
    {
        request()->merge([
            'number' => 'abc',
            'items' => ['3', '食料品'],
            'flag' => '1',
        ]);

        $this->assertSame(0, json_decode(Html::encodeJsJsonValue('number', null, 'numeric')));
        $this->assertTrue(json_decode(Html::encodeJsJsonValue('flag', null, 'bool')));

        // 数値でない要素を落としていた。小項目名のような文字列も残すこと。
        $this->assertSame(['3', '食料品'], json_decode(Html::encodeJsJsonValue('items', null, 'array'), true));

        $this->assertSame('null', Html::encodeJsJsonValue('missing'));
    }

    /**
     * 文字列を期待する項目へ ?keyword[]=x のように配列が来ても落ちないこと。
     * 配列を文字列へ倒すと PHP 8 は警告を出し、Laravel はそれを例外に変える。
     */
    public function testEncodeJsJsonValueSurvivesArrayForStringField()
    {
        request()->merge(['keyword' => ['x']]);

        $this->assertSame('', json_decode(Html::encodeJsJsonValue('keyword')));
    }

    /**
     * リンクの href を、ブラウザが送るクエリとして読み直す。
     *
     * @param string $markup
     * @return array
     */
    private function queryOf($markup)
    {
        preg_match('/href="([^"]*)"/', $markup, $matches);
        parse_str((string) parse_url(html_entity_decode($matches[1]), PHP_URL_QUERY), $query);

        return $query;
    }
}
