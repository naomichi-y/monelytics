// @ts-check
const { test, expect } = require('@playwright/test');
const { login, formatDate, formatDateWithWeek, formatMonth, reportTable } = require('./helpers');

/**
 * 集計画面はどれも、サーバが組んだ HTML の断片を $.get で差し込む作りになって
 * いる。壊れるのは JS 側でも PHP 側でもなく、その継ぎ目 (URL、要素の id、
 * クエリの引き継ぎ) なので、ここを画面越しに押さえる。
 */
/**
 * 推移グラフの Highcharts インスタンスを取り出して fn に渡す。
 *
 * @param {import('@playwright/test').Page} page
 * @param {Function} fn
 */
function chartEvaluate(page, fn) {
  return page.locator('#yearly_trend_chart').evaluate(
    (node, body) => {
      const chart = Highcharts.charts.filter(Boolean).find((entry) => entry.renderTo === node);

      return new Function('chart', `return (${body})(chart);`)(chart);
    },
    fn.toString()
  );
}

test.describe('集計', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
  });

  test('月別集計のタブを切り替えると、その中身が読み込まれる', async ({ page }) => {
    await page.goto(`/summary/monthly?date_month=${formatMonth(new Date())}`);

    // 既定は集計表。小項目名が出ていれば断片の差し込みまで届いている。
    await expect(reportTable(page).getByText('食料品').first()).toBeVisible();

    await page.getByRole('tab', { name: 'カレンダー' }).click();
    // カレンダーにしかない要素で待つ。集計表のタブは切り替えたあとも DOM に
    // 残り、表の下に期間の注記を持つので、'日' の文字を探すだけでは
    // カレンダーが届いていなくても通る。
    await expect(page.locator('#tabs .amount-row').first()).toBeVisible();

    await page.getByRole('tab', { name: 'ランキング' }).click();
    await expect(page.locator('#tabs')).toContainText('E2E スーパー');
  });

  /**
   * 選んだタブは URL に残す。クッキーに入れていた頃は、同じ画面を 2 つ開くと
   * 後から切り替えたほうに引きずられ、URL を人に渡しても相手には別のタブが
   * 出ていた。
   */
  test('選んだタブが URL に残り、開き直しても同じタブが出る', async ({ page }) => {
    await page.goto(`/summary/monthly?date_month=${formatMonth(new Date())}`);

    await page.getByRole('tab', { name: 'ランキング' }).click();
    await expect(page.locator('#tabs')).toContainText('利用頻度ランキング');

    // 番号ではなく名前。並べ替えたときに別のタブを指さないこと、URL を見て
    // どのタブか読めることの両方を、ここで押さえる。
    expect(new URL(page.url()).searchParams.get('tab')).toBe('ranking');

    await page.reload();
    await expect(page.getByRole('tab', { name: 'ランキング' })).toHaveAttribute('aria-selected', 'true');

    // 渡された URL から直接開いても同じタブ。
    const url = page.url();
    await page.goto('/dashboard');
    await page.goto(url);
    await expect(page.getByRole('tab', { name: 'ランキング' })).toHaveAttribute('aria-selected', 'true');
  });

  /**
   * 知らないタブ名を渡されても落ちず、先頭のタブを出す。URL は人が書き換えも
   * するし、タブの名前を変えたあとの古いリンクも届く。
   */
  test('知らないタブ名は先頭のタブになる', async ({ page }) => {
    await page.goto(`/summary/monthly?date_month=${formatMonth(new Date())}&tab=nosuchtab`);

    await expect(page.getByRole('tab', { name: '集計表' })).toHaveAttribute('aria-selected', 'true');
    await expect(reportTable(page).getByText('食料品').first()).toBeVisible();
  });

  /**
   * 月を変える、詳細検索を掛ける、はどちらも GET のフォームで、送信時に
   * クエリを自分の入力欄から組み直す。タブを持たせないと、そのたびに
   * 集計表へ戻ってしまう。
   */
  test('月を変えても詳細検索を掛けてもタブが残る', async ({ page }) => {
    await page.goto(`/summary/monthly?date_month=${formatMonth(new Date())}`);

    await page.getByRole('tab', { name: 'カレンダー' }).click();
    await expect(page.locator('#tabs .amount-row').first()).toBeVisible();

    // 月の選択は変更と同時に送信される。
    const previous = formatMonth(new Date(new Date().setDate(0)));
    await page.locator('#date_month').selectOption(previous);

    await expect(page).toHaveURL(new RegExp(`date_month=${previous}`));
    await expect(page.getByRole('tab', { name: 'カレンダー' })).toHaveAttribute('aria-selected', 'true');

    // 詳細検索のモーダルは ajax で後から差し込まれる。
    await page.getByText('詳細検索').click();
    await page.locator('#search_modal').getByRole('button', { name: '検索' }).click();

    await expect(page.getByRole('tab', { name: 'カレンダー' })).toHaveAttribute('aria-selected', 'true');

    // 前月・翌月も同じ。リンクで飛ばさずフォームで送っているのはこのため。
    await page.getByRole('button', { name: '前月' }).click();

    await expect(page.getByRole('tab', { name: 'カレンダー' })).toHaveAttribute('aria-selected', 'true');
  });

  /**
   * 月を送るボタンは、記録のある月の間だけを動く。セレクトは記録のある月しか
   * 選択肢に持たないため、暦の上での隣へ送ると選択が「未指定」へ落ちる。
   *
   * その向きに記録がなければ押せない。シードの最も新しい月は当月なので、
   * 開いた時点で翌月は押せず、前月へ送ると押せるようになる。
   */
  test('前月・翌月で記録のある月を行き来できる', async ({ page }) => {
    const current = formatMonth(new Date());
    const previous = formatMonth(new Date(new Date().setDate(0)));

    await page.goto(`/summary/monthly?date_month=${current}`);

    await expect(page.getByRole('button', { name: '翌月' })).toBeDisabled();

    await page.getByRole('button', { name: '前月' }).click();

    await expect(page).toHaveURL(new RegExp(`date_month=${previous}`));
    await expect(page.locator('#date_month')).toHaveValue(previous);
    await expect(page.getByRole('button', { name: '翌月' })).toBeEnabled();

    await page.getByRole('button', { name: '翌月' }).click();

    await expect(page.locator('#date_month')).toHaveValue(current);
  });

  /**
   * 以前使っていた jquery.cookie は path を指定せずに書いていた。その場合の
   * 保存先はブラウザが決め、URL の「最後の / まで」になる。つまり
   * /summary/yearly で書いたものは /summary に付く。js-cookie は "/" に書く。
   *
   * 両方が残るとブラウザはパスの長いほうを先に並べ、js-cookie は最初に
   * 見つけたものを返して打ち切るため、古い値が新しい値を隠し続ける。
   *
   * タブは URL に移したので、クッキーに残っているのはグラフの絞り込みだけ。
   * まっさらなブラウザでは起きないため、古い Cookie を自分で置いて確かめる。
   */
  test('移行前のパス付きクッキーが残っていてもグラフの絞り込みは保持される', async ({ page, context }) => {
    const year = new Date().getFullYear();
    const url = new URL(page.url());

    await context.addCookies([{
      name: 'yearly_summary-balance_type',
      value: '1',
      domain: url.hostname,
      path: '/summary',
    }]);

    await page.goto(`/summary/yearly?begin_year=${year - 2}&end_year=${year}&output_type=2`);
    await page.getByRole('tab', { name: '推移グラフ' }).click();

    await page.selectOption('#trend_balance_type', '2');
    await expect(page.locator('#yearly_trend_chart svg')).toBeVisible();

    await page.reload();
    await page.getByRole('tab', { name: '推移グラフ' }).click();

    await expect(page.locator('#trend_balance_type')).toHaveValue('2');
  });

  /**
   * タブの中身はどれも ajax。jQuery UI は切り替えた瞬間に空のパネルを見せて
   * 応答を待つため、集計表のように重いものだと、その間タブの枠が見出しだけの
   * 高さまで縮んでいた (564px から 67px)。届くとまた伸びるので下にあるものが
   * 上下に飛び、待っているのか壊れたのかも分からなかった。
   */
  test('タブの読み込み中は待っていることが出て、枠が縮まない', async ({ page }) => {
    // 応答を遅らせて、読み込んでいる最中を掴めるようにする。
    await page.route('**/summary/monthly/report*', async (route) => {
      await new Promise((resolve) => setTimeout(resolve, 1500));

      return route.continue();
    });

    await page.goto(`/summary/monthly?date_month=${formatMonth(new Date())}&tab=calendar`);

    const tabs = page.locator('#tabs');
    await expect(tabs).toBeVisible();

    const before = (await tabs.boundingBox()).height;

    await page.getByRole('tab', { name: '集計表' }).click();

    const loading = page.getByRole('status');
    await expect(loading).toBeVisible();
    await expect(loading).toContainText('読み込んでいます');

    // 待っている間も、切り替える前と同じ高さを保つ。
    const during = (await tabs.boundingBox()).height;
    expect(during).toBeGreaterThanOrEqual(before - 1);

    // 届いたら消える。確保した高さも外す。
    await expect(loading).toBeHidden();
    await expect(tabs).toContainText('大項目');
  });

  /**
   * グラフのタブは、届いた断片が空の div を置くだけで、中身はそこから
   * もう一度取りに行く。タブの読み込みはその時点で終わっているので、
   * 待っている間タブが絞り込みだけの帯になり、中が空になっていた。
   */
  test('グラフを取りに行っている間もタブは空にならない', async ({ page }) => {
    await page.route('**/summary/yearly/line-chart-data*', async (route) => {
      await new Promise((resolve) => setTimeout(resolve, 1500));

      return route.continue();
    });

    const year = new Date().getFullYear();
    await page.goto(`/summary/yearly?begin_year=${year - 2}&end_year=${year}&output_type=2&tab=report`);
    await expect(page.locator('#tabs')).toBeVisible();

    await page.getByRole('tab', { name: '推移グラフ' }).click();

    // グラフを描く場所そのものに出ていること。タブ側の表示は断片が届いた
    // 時点で消えるため、ここが空だと帯だけが残る。
    const chart = page.locator('#yearly_trend_chart');
    await expect(chart.getByRole('status')).toBeVisible();
    await expect(chart.getByRole('status')).toContainText('読み込んでいます');

    await expect(chart.locator('svg')).toBeVisible();
    await expect(chart.getByRole('status')).toHaveCount(0);
  });

  /**
   * 集計表は届いた時点では素の幅のまま置かれ、断片の script が
   * fixTableHeader を呼ぶまで組み直されない。年別集計の表は本来の幅が
   * 5000px を超えるため、その一瞬だけタブの枠を突き抜けて画面の外まで
   * 伸びていた。
   *
   * 組み直しは重く、その間ブラウザの他の処理が止まるので、画面の絵を
   * 連続で撮っても掴めない。差し込まれた瞬間の状態を見る。
   */
  test('組み直す前の集計表は描かれない', async ({ page }) => {
    // 本来の幅が箱に収まらない表を返す。シードの表は狭くて再現しない。
    await page.route('**/summary/yearly/report*', (route) => {
      const columns = Array.from({ length: 40 }, (_, i) => `<th>項目${i + 1}</th>`).join('');
      const rows = Array.from({ length: 20 }, () =>
        '<tr>' + Array.from({ length: 41 }, () => '<td>1,234,567 円</td>').join('') + '</tr>').join('');

      return route.fulfill({
        contentType: 'text/html; charset=utf-8',
        body: `<script>
            $(function() {
              $('#tab-container').fixTableHeader({ table: '#table-selector', fixRows: 1, fixCols: 1 });
            });
          </script>
          <div id="tab-container">
            <table class="table" id="table-selector">
              <thead><tr><th>年月</th>${columns}</tr></thead>
              <tbody>${rows}</tbody>
            </table>
          </div>`,
      });
    });

    const year = new Date().getFullYear();
    await page.goto(`/summary/yearly?begin_year=${year - 2}&end_year=${year}&output_type=1&tab=line-chart`);
    await expect(page.locator('#tabs')).toBeVisible();

    // 差し込みは script の実行と同じ task で終わるため、後から見に行っても
    // 間に合わない。変化した時点で控える。
    await page.evaluate(() => {
      window.__states = [];
      const tabs = document.querySelector('#tabs');

      new MutationObserver(() => {
        const container = document.querySelector('#tab-container');

        if (!container) {
          return;
        }

        const table = container.querySelector('table');

        window.__states.push({
          visibility: getComputedStyle(container).visibility,
          containerWidth: container.getBoundingClientRect().width,
          tableWidth: table ? table.getBoundingClientRect().width : 0,
          // 組み直すと表は tablefix の作る div の中へ入る。箱の直下に表が
          // 居るのは、まだ素のままということ。
          raw: container.firstElementChild ? container.firstElementChild.tagName === 'TABLE' : false,
        });
      }).observe(tabs, { childList: true, subtree: true });
    });

    await page.getByRole('tab', { name: '集計表' }).click();
    await expect(page.locator('#tab-container')).toBeVisible();

    const states = await page.evaluate(() => window.__states);
    expect(states.length).toBeGreaterThan(0);

    // 素のまま、かつ箱に収まらない幅で置かれている間は一度も見えていないこと。
    // 組み直したあとは div の中でスクロールするので、幅が超えていてよい。
    const raw = states.filter((state) => state.raw && state.tableWidth > state.containerWidth + 1);
    expect(raw.length).toBeGreaterThan(0);

    for (const state of raw) {
      expect(state.visibility).toBe('hidden');
    }

    // 組み直しを持たない画面でも隠したままにならないこと。
    await expect(page.locator('#tab-container')).toHaveCSS('visibility', 'visible');

    // 組み上がったあとは枠の内側に収まること。待たせる間に表を流れから
    // 外して幅を測らせると、padding のぶん広く組まれて枠から出る。
    const box = await page.evaluate(() => {
      const tabs = document.querySelector('#tabs').getBoundingClientRect();
      const container = document.querySelector('#tab-container').getBoundingClientRect();

      return { tabs: tabs.right, container: container.right };
    });

    expect(box.container).toBeLessThanOrEqual(box.tabs);
  });

  /**
   * 帯の検索は日別集計へ送る。そちらにタブはないので、意味のない値を
   * クエリに残さないこと。
   */
  test('行き先の違うフォームにはタブを付けない', async ({ page }) => {
    await page.goto(`/summary/monthly?date_month=${formatMonth(new Date())}`);

    await page.getByRole('tab', { name: 'ランキング' }).click();
    await expect(page.locator('#tabs')).toContainText('利用頻度ランキング');

    await page.getByPlaceholder('キーワード').fill('E2E スーパー');
    await page.getByPlaceholder('キーワード').press('Enter');

    await expect(page).toHaveURL(/\/summary\/daily\?/);
    expect(new URL(page.url()).searchParams.has('tab')).toBe(false);
  });

  /**
   * カレンダーの 2 段の金額は、上が変動収支で下が固定収支。以前は段の位置で
   * しか区別できず、表の下に「※括弧内は固定収支」と書いてあったが、括弧は
   * 2015 年の最初のコミットから一度も付いていなかった。
   *
   * ラベルを付けたうえで注釈を外したので、両方をここで押さえる。金額の右端が
   * 揃うことまで見るのは、揃っていないと 2 段が別の列に見えるため。
   */
  test('カレンダーの金額に変動と固定のラベルが付く', async ({ page }) => {
    await page.goto(`/summary/monthly?date_month=${formatMonth(new Date())}`);
    await page.getByRole('tab', { name: 'カレンダー' }).click();

    // 集計表のタブは切り替えたあとも DOM に残るため、カレンダーにしかない
    // .amount-row を持つセルだけを対象にする。
    const cells = page.locator('#tabs td').filter({ has: page.locator('.amount-row') });
    await expect(cells.first().locator('.cost-type').first()).toHaveText('変動');

    // 固定収支のある日はシードの給与。その日のセルで 2 段を突き合わせる。
    const cell = cells.filter({ hasText: '固定' }).first();
    await expect(cell.locator('.cost-type')).toHaveText(['変動', '固定']);

    const rights = await cell.locator('.money').evaluateAll(
      (nodes) => nodes.map((node) => Math.round(node.getBoundingClientRect().right))
    );
    expect(new Set(rights).size).toBe(1);

    // 実態と食い違っていた注釈は消した。戻ってきていないこと。
    await expect(page.locator('#tabs')).not.toContainText('括弧');
  });

  /**
   * 今日のセルには色を付ける指定があったが、Bootstrap 5 のセルの規則に詳細度で
   * 負けて、どの日とも同じ白で描かれていた。指定していた色も行ハイライトと
   * 同じベージュで、当たっていても今日の週にマウスを乗せると見分けが付かない。
   *
   * 色はクラスの有無ではなく計算後の値で比べる。クラスはずっと付いていて、
   * 壊れていたのは当たり方のほうだったため。
   */
  test('カレンダーの今日のセルは色が変わり、行にマウスを乗せても残る', async ({ page }) => {
    const today = new Date();

    await page.goto(`/summary/monthly?date_month=${formatMonth(today)}&tab=calendar`);

    const cells = page.locator('#tabs td').filter({ has: page.locator('.amount-row') });
    const todayCell = page.locator('#tabs td[aria-current="date"]');
    await expect(todayCell).toHaveCount(1);
    await expect(todayCell.locator('.date')).toContainText(String(today.getDate()));

    // 背景は inset の box-shadow で重ねて描かれる。その色を読む。
    const shade = (locator) => locator.evaluate((node) => getComputedStyle(node).boxShadow);

    // マウスを表の外へ逃がし、どの行もハイライトされていない状態で比べる。
    await page.mouse.move(0, 0);

    const other = cells.filter({ hasNot: page.locator('[aria-current]') }).first();
    const idle = await shade(other);
    const marked = await shade(todayCell);
    expect(marked).not.toBe(idle);

    // ハイライトされたほかの行の色とも違う。
    await other.hover();
    expect(marked).not.toBe(await shade(other));

    // 今日の週に乗せても、今日の色は上書きされない。
    await todayCell.hover();
    expect(await shade(todayCell)).toBe(marked);
  });

  test('集計表の金額から日別集計へ検索条件が引き継がれる', async ({ page }) => {
    const month = formatMonth(new Date());

    await page.goto(`/summary/monthly?date_month=${month}`);

    // 見ている月の列は右端。左の 2 列は前々月・前月で、実日付の範囲で飛ぶ。
    const foodRow = reportTable(page).getByRole('row').filter({ hasText: '食料品' });
    await foodRow.getByRole('link').last().click();

    await expect(page).toHaveURL(/\/summary\/daily\?/);

    // 小項目が URL に乗っていること。ここが壊れると、絞り込んだはずの
    // 一覧に関係のない行が出る。
    const url = new URL(page.url());
    expect(url.searchParams.get('date_month')).toBe(month);
    expect(url.searchParams.getAll('activity_category_item_id[]').length).toBeGreaterThan(0);

    // 引き継いだ条件で絞り込まれた結果が出ていること。
    const rows = page.locator('tr[data-id]');
    await expect(rows.first()).toContainText('食料品');
  });

  /**
   * 期間を付けずに開いたときは当月だけを出す。
   *
   * 以前は期間が一切効かず、全期間が発生日の降順で並んでいた。1 ページ目は
   * 最近の行で埋まるので当月に見えるが、先頭に来るのは未来日の行で、当月の
   * つもりの画面に翌年の収支が混ざっていた。帯のセレクトは当月を出している
   * ため、一覧だけが別の期間を見ていることに気付けない。
   */
  test('期間を指定せずに開くと当月だけが出る', async ({ page }) => {
    await page.goto('/summary/daily');

    // セレクトと一覧が同じ月を指していること。ここが割れると画面が嘘をつく。
    await expect(page.locator('#date_month')).toHaveValue(formatMonth(new Date()));

    // 件数では見ない。登録系のスペックが当月に行を足していくため。
    const listRows = page.locator('tr[data-id]');

    await expect(listRows.filter({ hasText: '当月の食料品' })).toHaveCount(1);
    await expect(listRows.filter({ hasText: '前々月の食料品' })).toHaveCount(0);
    await expect(listRows.filter({ hasText: '昨年の食料品' })).toHaveCount(0);

    // 「未指定」を選べば従来どおり全期間を見られる。既定を当月にしたことで
    // そちらが塞がっていないこと。
    await page.locator('#date_month').selectOption('all');

    await expect(page).toHaveURL(/date_month=all/);
    await expect(page.locator('tr[data-id]').filter({ hasText: '前々月の食料品' })).toHaveCount(1);
  });

  /**
   * 帯の検索窓は期間で絞らない。どの画面からでも押せる入口なので、探して
   * いるものが今いる月にあるとは限らない。
   *
   * 期間を付けずに /summary/daily へ送ると DailyPaginateCondition が当月を
   * 既定にするため (@see 「期間を指定せずに開くと当月だけが出る」)、当月の
   * 1 件しか出ず、過去の分は無いように見えていた。
   */
  test('帯の検索窓は期間で絞らずに探す', async ({ page }) => {
    // 当月以外の画面から押しても同じであること。
    await page.goto(`/summary/daily?date_month=${formatMonth(new Date(new Date().getFullYear(), new Date().getMonth() - 2, 1))}`);

    await page.getByPlaceholder('キーワード').fill('E2E スーパー');
    await page.getByPlaceholder('キーワード').press('Enter');

    // 全期間を指す値が URL に乗り、月セレクトも「未指定」になること。
    // ここが割れると、何で絞っているのかが画面と食い違う。
    await expect(page).toHaveURL(/date_month=all/);
    await expect(page.locator('#date_month')).toHaveValue('all');

    // 件数では見ない。登録系のスペックが当月に行を足していくため。
    //
    // 行ではなくセルの完全一致で数える。行に対する部分一致だと「一昨年の
    // 食料品」が「昨年の食料品」にも当たり、2 件に見える。
    for (const content of ['当月の食料品', '前月の食料品', '前々月の食料品', '昨年の食料品', '一昨年の食料品']) {
      await expect(page.getByRole('cell', { name: content, exact: true })).toHaveCount(1);
    }

    // キーワードは効いていること。全期間にしただけで素通しになっていない。
    await expect(page.getByRole('cell', { name: '当月の給与', exact: true })).toHaveCount(0);
  });

  /**
   * 日付範囲で絞っている間は、帯から月セレクトを消して期間だけを出す。
   *
   * 範囲と月の両方が送られると getDateRange は範囲を優先するので、月を選べても
   * 結果は変わらず、選択と表示が食い違う。無効にして残す形も試したが、
   * form-select は幅 100% で、横に期間を並べると場所を取り合って縮み、
   * ドロップダウンの矢印が月の末尾に重なった。
   *
   * 期間は曜日付きで出す。一覧の発生日が曜日付きなので、ここだけ無いと
   * 同じ日付が違う書き方で並ぶ。
   */
  test('日付範囲で絞ると月セレクトが消え、効いている期間が出る', async ({ page }) => {
    const today = new Date();
    const target = new Date(today.getFullYear(), today.getMonth() - 2, 1);
    const lastDay = new Date(target.getFullYear(), target.getMonth() + 1, 0);
    const begin = formatDate(target);
    const end = formatDate(lastDay);

    await page.goto('/summary/daily');
    await page.getByText('詳細検索').click();

    const modal = page.locator('#search_modal');
    await expect(modal).toBeVisible();

    await modal.locator('#begin_date').fill(begin);
    await modal.locator('#end_date').fill(end);
    await modal.getByRole('button', { name: '検索' }).click();

    // 一覧が範囲どおりに絞られていること。
    const listRows = page.locator('tr[data-id]');
    await expect(listRows.filter({ hasText: '前々月の食料品' })).toHaveCount(1);
    await expect(listRows.filter({ hasText: '当月の食料品' })).toHaveCount(0);

    // 月セレクトは消え、効いている期間が曜日付きで読めること。
    await expect(page.locator('#date_month')).toHaveCount(0);
    await expect(page.locator("[id='search_form']")).toContainText(
      `${formatDateWithWeek(target)} 〜 ${formatDateWithWeek(lastDay)}`
    );
  });

  /**
   * モーダルの中の月指定も、日付範囲が入っている間は操作させない。
   *
   * 併せて、モーダルの操作が裏の画面に漏れないこと。月指定のセレクトは本体と
   * id が重なっており、モーダルは document.body へ差し込まれるため、
   * $("#date_month") が本体側に当たっていた。日付範囲を入れると、モーダル
   * ではなく裏の画面のセレクトが「未指定」に書き換わっていた。
   */
  test('モーダルで日付範囲を入れると月指定が無効になり、裏の画面は触られない', async ({ page }) => {
    const month = formatMonth(new Date());

    await page.goto(`/summary/daily?date_month=${month}`);
    await page.getByText('詳細検索').click();

    const modal = page.locator('#search_modal');
    const modalMonth = modal.locator('#search_date_month');

    await expect(modal).toBeVisible();
    await expect(modalMonth).toBeEnabled();

    await modal.locator('#begin_date').fill(formatDate(new Date()));

    await expect(modalMonth).toBeDisabled();

    // 裏の画面のセレクトは選んだ月のまま。
    await expect(page.locator('#date_month')).toHaveValue(month);

    // クリアで戻せること。戻せないと、範囲を一度入れたら月へ帰れなくなる。
    await modal.getByRole('button', { name: 'クリア' }).click();

    await expect(modalMonth).toBeEnabled();
    await expect(modal.locator('#begin_date')).toHaveValue('');
  });

  /**
   * 詳細検索は、今その画面に効いている条件のまま開く。
   *
   * モーダルへ渡す値をリクエストから読み直し、月指定だけ date('Y-m') を既定に
   * していたころは、日付範囲で絞っている画面 (URL に date_month が無い) から
   * 開いても月指定が当月になっていた。範囲で見ているのに月を選んでいるように
   * 見え、そのまま検索すると当月へ戻る。
   *
   * 場所で絞っているときはキーワード欄にその場所を出す。モーダルに location の
   * 欄は無いため、空のまま開くと何で絞られているのかが画面から分からない。
   */
  test('日付範囲と場所で絞った画面の詳細検索が、その条件のまま開く', async ({ page }) => {
    const today = new Date();
    const begin = formatDate(new Date(today.getFullYear(), today.getMonth(), 1));
    const end = formatDate(today);

    await page.goto(`/summary/daily?location=${encodeURIComponent('E2E スーパー')}&begin_date=${begin}&end_date=${end}`);
    await page.getByText('詳細検索').click();

    const modal = page.locator('#search_modal');
    await expect(modal).toBeVisible();

    // 月は選んでいない。当月が入っていると、検索し直しただけで範囲が消える。
    await expect(modal.locator('#search_date_month')).toHaveValue('all');
    await expect(modal.locator('#search_date_month')).toBeDisabled();

    await expect(modal.locator('#begin_date')).toHaveValue(begin);
    await expect(modal.locator('#end_date')).toHaveValue(end);

    // 絞り込んでいる場所が読めること。
    await expect(modal.locator("[name='keyword']")).toHaveValue('E2E スーパー');
  });

  /**
   * 金額の範囲は符号を外した額で比べる。支出は DB 上マイナスだが、画面で
   * 「1000 〜 2000」と入れた人が探しているのは 1,000 〜 2,000 円の支出。
   *
   * 指定した範囲は詳細検索を開き直しても残ること。モーダルへ渡す値は
   * index 側の $.get が並べているので、そこに足し忘れると検索は効くのに
   * 開き直すと空欄になり、何で絞っているのかが画面から読めなくなる。
   */
  test('詳細検索で金額の範囲を指定すると、その額の支出だけが並ぶ', async ({ page }) => {
    await page.goto('/summary/daily?date_month=all');
    await page.getByText('詳細検索').click();

    const modal = page.locator('#search_modal');
    await expect(modal).toBeVisible();

    await modal.getByLabel('金額').fill('1000');
    await modal.locator("[name='max_amount']").fill('2000');
    await modal.getByRole('button', { name: '検索' }).click();

    await expect(page).toHaveURL(/min_amount=1000/);

    for (const content of ['前月の食料品', '前々月の食料品']) {
      await expect(page.getByRole('cell', { name: content, exact: true })).toHaveCount(1);
    }

    for (const content of ['当月の食料品', '昨年の食料品', '当月の給与']) {
      await expect(page.getByRole('cell', { name: content, exact: true })).toHaveCount(0);
    }

    await page.getByText('詳細検索').click();
    await expect(modal).toBeVisible();
    await expect(modal.locator("[name='min_amount']")).toHaveValue('1000');
    await expect(modal.locator("[name='max_amount']")).toHaveValue('2000');
  });

  /**
   * 金額欄は日付範囲と同じ幅の列に「円」を接尾辞で置いている。狭い列に
   * 単位を足すと、単位だけが次の行へ落ちたり、桁の多い値の頭が欄に隠れたり
   * する。常用する桁より多い 7 桁で、欄に収まり単位が横に並ぶことを測る。
   */
  test('詳細検索の金額欄に 7 桁が収まり、単位が横に並ぶ', async ({ page }) => {
    await page.goto('/summary/daily');
    await page.getByText('詳細検索').click();

    const modal = page.locator('#search_modal');
    await expect(modal).toBeVisible();

    for (const name of ['min_amount', 'max_amount']) {
      const input = modal.locator(`[name='${name}']`);
      await input.fill('1234567');
      await input.focus();

      const overflow = await input.evaluate((node) => node.scrollWidth - node.clientWidth);
      expect(overflow).toBe(0);

      // 2 つの位置は 1 回の evaluate で同じ瞬間に測る。モーダルは開くときに
      // 上から滑り降りてくる (.modal.fade の transform)。boundingBox() を
      // 2 回続けて呼ぶと、その間にモーダルが動いた分だけ縦位置がずれ、
      // 横に並んでいるのに 1px 前後の差で落ちることがあった。
      const [inputBox, unitBox] = await input.evaluate((node) => {
        const rect = (element) => {
          const { x, y, width } = element.getBoundingClientRect();
          return { x, y, width };
        };
        return [rect(node), rect(node.nextElementSibling)];
      });
      expect(unitBox.y).toBe(inputBox.y);
      expect(unitBox.x).toBeGreaterThanOrEqual(inputBox.x + inputBox.width - 1);
    }
  });

  /**
   * 帯のセレクトと詳細検索の月指定は同じ値で開く。
   *
   * 既定の当月を画面ごとに date('Y-m') と書いていたころ、詳細検索だけが
   * Condition の値 (指定なし) を見て「未指定」で開いていた。帯は当月を
   * 指しているのに、詳細検索をそのまま押すと全期間の集計になる。
   */
  test('月別集計の詳細検索は帯と同じ月で開く', async ({ page }) => {
    const month = formatMonth(new Date());

    await page.goto('/summary/monthly');
    await expect(page.locator('#date_month')).toHaveValue(month);

    await page.getByText('詳細検索').click();

    const modal = page.locator('#search_modal');
    await expect(modal).toBeVisible();
    await expect(modal.locator('#search_date_month')).toHaveValue(month);

    // 月を選んでいるときも同じ値で開くこと。
    //
    // 月は実行日から組む。帯のセレクトは記録のある月しか選択肢に持たず、
    // シードが作るのは当月・前月・前々月だけ。以前は '2026-08' を直に
    // 書いており、その月が前々月より古くなった 2026-11 から落ちていた。
    const today = new Date();
    const previous = formatMonth(new Date(today.getFullYear(), today.getMonth() - 1, 1));

    await page.goto(`/summary/monthly?date_month=${previous}`);
    await expect(page.locator('#date_month')).toHaveValue(previous);

    await page.getByText('詳細検索').click();
    await expect(modal).toBeVisible();
    await expect(modal.locator('#search_date_month')).toHaveValue(previous);
  });

  /**
   * 月別集計も日付範囲で絞っている間は日別と同じ扱いにする。月のセレクトは
   * 出さずに効いている期間を出し、前月・翌月は押せない。
   *
   * 前月・翌月はセレクトへ月を入れてフォームを送る作りなので、セレクトが
   * 出ていない状態で押せると、月の入らないまま送られる。
   *
   * カレンダーだけは月を必要とする (範囲を受け取らない) ので、タブの URL には
   * 月を渡したまま残してある。範囲指定のままでも開けること。
   */
  test('月別集計も日付範囲で絞ると月セレクトが消え、前月・翌月が押せなくなる', async ({ page }) => {
    const today = new Date();
    const first = new Date(today.getFullYear(), today.getMonth() - 1, 1);
    const begin = formatDate(first);
    const end = formatDate(today);

    await page.goto(`/summary/monthly?begin_date=${begin}&end_date=${end}`);

    await expect(page.locator('#date_month')).toHaveCount(0);
    await expect(page.locator("[id='search_form']")).toContainText(
      `${formatDateWithWeek(first)} 〜 ${formatDateWithWeek(today)}`
    );

    const steps = page.locator('.month_step');
    await expect(steps).toHaveCount(2);
    await expect(steps.nth(0)).toBeDisabled();
    await expect(steps.nth(1)).toBeDisabled();

    // 詳細検索は未指定で開く。当月が入っていると、検索し直しただけで範囲が消える。
    await page.getByText('詳細検索').click();

    const modal = page.locator('#search_modal');
    await expect(modal).toBeVisible();
    await expect(modal.locator('#search_date_month')).toHaveValue('all');
    await expect(modal.locator('#search_date_month')).toBeDisabled();

    await page.locator('#search_modal').getByRole('button', { name: '閉じる' }).click();
    await expect(modal).toBeHidden();

    // カレンダーは月で描くタブ。範囲のままでも開けること。
    await page.getByRole('tab', { name: 'カレンダー' }).click();
    await expect(page.locator('#tabs .amount-row').first()).toBeVisible();
  });

  /**
   * 月別集計の詳細検索も同じ作りで、同じ取り違えを持っていた。日別だけ直すと
   * 片方に残る。
   */
  test('月別集計でもモーダルの日付範囲が裏の画面を触らない', async ({ page }) => {
    const month = formatMonth(new Date());

    await page.goto(`/summary/monthly?date_month=${month}`);
    await page.getByText('詳細検索').click();

    const modal = page.locator('#search_modal');
    const modalMonth = modal.locator('#search_date_month');

    await expect(modal).toBeVisible();
    await expect(modalMonth).toBeEnabled();

    await modal.locator('#begin_date').fill(formatDate(new Date()));

    await expect(modalMonth).toBeDisabled();
    await expect(page.locator('#date_month')).toHaveValue(month);

    await modal.getByRole('button', { name: 'クリア' }).click();

    await expect(modalMonth).toBeEnabled();
  });

  /**
   * 日別集計の場所は、その場所だけに絞った日別集計へのリンクになっている。
   * 月別集計の利用頻度ランキングが以前から同じ遷移を持っており、一覧側だけが
   * ただの文字列で、同じ場所を見たいときに詳細検索を開き直す必要があった。
   *
   * 引き継ぐのは表示中の絞り込みそのもの。View で Request から組み直すと、
   * Condition が既定値で埋めている sort_field や limit が抜け、踏んだ先で
   * 並び順や件数が変わる。
   *
   * 場所が空の行はリンクにしない。Service 側が strlen で空の条件を捨てるため、
   * 押しても絞り込みは効かず、同じ一覧が出るだけになる。
   */
  test('日別集計の場所からその場所だけに絞り込める', async ({ page }) => {
    const month = formatMonth(new Date());

    await page.goto(`/summary/daily?date_month=${month}`);

    const listRows = page.locator('tr[data-id]');

    // 場所の空いている行 (シードの給与) はリンクを持たない。金額も日付も
    // リンクではないので、行ごと数えれば足りる。
    await expect(listRows.filter({ hasText: '当月の給与' }).getByRole('link')).toHaveCount(0);

    await listRows
      .filter({ hasText: '当月の食料品' })
      .getByRole('link', { name: 'E2E スーパー' })
      .click();

    // 場所と、元の画面が見ていた期間の両方が URL に乗ること。期間が落ちると
    // 絞り込んだつもりで全期間の一覧が出る。
    //
    // 期間は元の画面が持っている形のまま。月を見ているなら date_month で、
    // 解決済みの実日付は足さない。足していたころは、月を見ているだけの人が
    // 踏んだ先まで「日付範囲指定」の画面になり、月のセレクトが操作不可に
    // なっていた。
    const target = new URL(page.url());

    expect(target.pathname).toBe('/summary/daily');
    expect(target.searchParams.get('location')).toBe('E2E スーパー');
    expect(target.searchParams.get('date_month')).toBe(month);
    expect(target.searchParams.get('begin_date')).toBeNull();
    expect(target.searchParams.get('end_date')).toBeNull();

    // 踏んだ先でも月を選び直せること。
    await expect(page.locator('#date_month')).toBeEnabled();
    await expect(page.locator('#date_month')).toHaveValue(month);

    // 当月の「E2E スーパー」はシードの食料品だけ。
    await expect(listRows).toHaveCount(1);
    await expect(listRows).toContainText('当月の食料品');
  });

  /**
   * 場所のリンクは小項目の絞り込みを引き継がない。場所を押すのは「この店で
   * 何に使ったか」を見たいときで、同じ店でも小項目は分かれる (食費と外食費
   * など)。引き継いでいたころは、小項目で絞った一覧から場所を押すと、別の
   * 小項目で付けた同じ店の記録が無いように見えていた。
   *
   * 他の絞り込み (期間やキーワード) は引き継いだまま。
   */
  test('日別集計の場所のリンクは小項目の絞り込みを外す', async ({ page }) => {
    await page.goto('/summary/daily?date_month=all&activity_category_item_id[]=1&keyword=' + encodeURIComponent('食料品'));

    await page.locator('tr[data-id]')
      .filter({ hasText: '前月の食料品' })
      .getByRole('link', { name: 'E2E スーパー' })
      .click();

    const target = new URL(page.url());

    expect(target.searchParams.get('location')).toBe('E2E スーパー');
    // http_build_query は配列を activity_category_item_id[0] の形で出す。
    // 名前を決め打ちで探すと、載っていても空に見える。
    expect([...target.searchParams.keys()].filter((key) => key.startsWith('activity_category_item_id'))).toEqual([]);
    expect(target.searchParams.get('date_month')).toBe('all');
    expect(target.searchParams.get('keyword')).toBe('食料品');
  });

  /**
   * リンクの既定色は黒。sandstone の #93c54b は黄緑で、一覧に何十個も並ぶと
   * 読みたい数字より色のほうが目立っていた。押せることは下線が伝える。
   *
   * 色はテーマの CSS 変数を上書きして決めているので、Bootstrap を上げ直すと
   * 黙って元の黄緑に戻る。効いているかどうかは計算後の値でしか分からない。
   */
  test('リンクの既定色が黒になっている', async ({ page }) => {
    const month = formatMonth(new Date());

    await page.goto(`/summary/daily?date_month=${month}`);

    const link = page.locator('tr[data-id]').getByRole('link', { name: 'E2E スーパー' }).first();

    await expect(link).toHaveCSS('color', 'rgb(0, 0, 0)');

    // 下線は残す。色を落とした分、押せる手掛かりはこれだけになる。
    await expect(link).toHaveCSS('text-decoration-line', 'underline');
  });

  /**
   * jquery.tablefix は呼ばれた時点の幅をピクセルで書き込む。以前は
   * それきりで、読み込み後にウィンドウを広げると表だけが元の幅のまま
   * 残り、右側が大きく空いていた。
   */
  test('ウィンドウ幅を変えても集計表が枠いっぱいに保たれる', async ({ page }) => {
    await page.setViewportSize({ width: 1100, height: 800 });
    await page.goto(`/summary/monthly?date_month=${formatMonth(new Date())}`);

    await expect(page.locator('#tab-container')).toBeVisible();

    const widths = () => page.evaluate(() => {
      const tables = document.querySelectorAll('#tab-container table');

      return {
        container: Math.round(document.querySelector('#tab-container').getBoundingClientRect().width),
        table: Math.round(tables[tables.length - 1].getBoundingClientRect().width),
      };
    });

    await expect.poll(async () => {
      const { container, table } = await widths();

      return container - table;
    }).toBeLessThan(10);

    await page.setViewportSize({ width: 1400, height: 800 });

    await expect.poll(async () => {
      const { container, table } = await widths();

      return container - table;
    }).toBeLessThan(10);
  });

  /**
   * 縦スクロールバーが出ると、その幅ぶん表がはみ出して横スクロールバーまで
   * 現れる。中身は収まっているので月別では止める。年別は列が多くて本当に
   * 入りきらないため、動かせるままにする。
   */
  test('横スクロールは入りきらない表にだけ出る', async ({ page }) => {
    const scrollers = () => page.evaluate(() => Array.from(document.querySelectorAll('#tab-container div'))
      .filter((node) => /auto/.test(node.style.overflow) || /auto/.test(node.style.overflowY))
      .map((node) => ({
        overflowX: getComputedStyle(node).overflowX,
        overflow: node.scrollWidth - node.clientWidth,
      })));

    await page.goto(`/summary/monthly?date_month=${formatMonth(new Date())}`);
    await expect.poll(async () => (await scrollers())[0]?.overflowX).toBe('hidden');

    // 列が入りきらない状態は、画面を狭めて作る。シードの小項目数では
    // 年別集計でも通常の幅に収まってしまう。
    await page.setViewportSize({ width: 520, height: 800 });
    await page.goto(`/summary/monthly?date_month=${formatMonth(new Date())}`);
    await expect.poll(async () => (await scrollers())[0]?.overflowX).toBe('auto');
  });

  /**
   * 前月の欄には前月の額そのものを、集計表と同じ向き (支出は負) で出す。
   * 率では元が小さい小項目が跳ね上がり、差額では負の額の隣で差の符号が
   * 読み違えられた。
   *
   * 当月は前月も今日と同じ日で切るので、切った期間を書く。書かないと、
   * 前月の月別集計と数字が合わずに間違って見える。書くのは表の下に 1 度
   * だけ、日付の範囲で (11/1〜11/6)、表の右端に揃える。見出しごとに
   * 「N日まで」と添えると、同じ文言が 3 列続いた。
   *
   * 額は他の金額欄と同じく、前月の期間で絞った日別集計へのリンクにする。
   */
  test('前月の欄に前月の額が出て、その明細へ飛べる', async ({ page }) => {
    const today = new Date();
    const previousBegin = new Date(today.getFullYear(), today.getMonth() - 1, 1);
    const previousLastDay = new Date(today.getFullYear(), today.getMonth(), 0).getDate();
    const cutDay = Math.min(today.getDate(), previousLastDay);

    await page.goto(`/summary/monthly?date_month=${formatMonth(today)}`);

    const table = reportTable(page);
    // 見出しは固定ヘッダが複製した表の側にある (reportTable は本体を指す)。
    // 「前月」ではなく月の名前で出る。
    const previousLabel = `${previousBegin.getMonth() + 1}月`;
    const heading = page.locator('#tab-container th').filter({ hasText: previousLabel }).first();
    await expect(heading).toHaveText(previousLabel);

    const note = page.locator('.cut-day-note');

    if (cutDay < previousLastDay) {
      const m = previousBegin.getMonth() + 1;
      await expect(note).toHaveCount(1);
      await expect(note).toContainText(cutDay === 1 ? `${m}/1` : `${m}/1〜${m}/${cutDay}`);
      await expect(note).not.toContainText(/[0-9]日まで/);

      // 表の下に置き、文字の右端を表の右端に揃える。
      const box = await note.boundingBox();
      const tableBox = await table.boundingBox();
      const textRight = await note.evaluate((node) => {
        const range = document.createRange();
        range.selectNodeContents(node);

        return range.getBoundingClientRect().right;
      });
      expect(box.y).toBeGreaterThanOrEqual(tableBox.y + tableBox.height);
      expect(Math.abs(textRight - (tableBox.x + tableBox.width))).toBeLessThanOrEqual(1);
    } else {
      await expect(note).not.toContainText(`${previousBegin.getMonth() + 1}/1`);
    }
    // 見出しは固定ヘッダが表ごと複製しているので、先頭で見る。
    await expect(page.locator('#tab-container thead').first()).not.toContainText(/[0-9]日まで/);

    // シードの前月の食料品は 1 日の 2,000 円だけ。どの日に走らせても切った範囲に入る。
    // 金額の列は 3 か月前・前々月・前月・今月の順。
    const cell = table.getByRole('row').filter({ hasText: '食料品' }).locator('td').nth(2);
    await expect(cell).toHaveText('-2,000 円');
    await expect(table).not.toContainText('%');

    await cell.getByRole('link').click();

    // 期間は実日付で渡っている (date_month ではない)。
    const previousMonth = String(previousBegin.getMonth() + 1).padStart(2, '0');
    await expect(page).toHaveURL(new RegExp(`begin_date=${previousBegin.getFullYear()}-${previousMonth}-01`));
    await expect(page.getByRole('cell', { name: '前月の食料品', exact: true })).toHaveCount(1);
    await expect(page.getByRole('cell', { name: '当月の食料品', exact: true })).toHaveCount(0);
  });

  /**
   * 金額の列は古い月から 3 か月前・前々月・前月・今月の 4 か月分が並び、
   * 見出しは月の名前で出る。
   * 「前々月」は読んで一瞬どの月か迷うため使わない。見ている月は現金と
   * クレジットに分けない。
   *
   * 前々月の額も他の欄と同じく、その月の期間で絞った日別集計へ飛べる。
   */
  test('集計表に 4 か月分が月の名前で並ぶ', async ({ page }) => {
    const today = new Date();
    const monthOf = (offset) => new Date(today.getFullYear(), today.getMonth() + offset, 1);
    const twoBefore = monthOf(-2);

    await page.goto(`/summary/monthly?date_month=${formatMonth(today)}`);

    const table = reportTable(page);
    await expect(table.getByRole('row').filter({ hasText: '食料品' })).toBeVisible();

    // 見出しの行は固定ヘッダが複製した表の側にある。日の注記は外して比べる。
    const headings = await page.locator('#tab-container thead').first().locator('th')
      .evaluateAll((cells) => cells.map((cell) => cell.firstChild.textContent.trim()));
    expect(headings).toEqual([
      '収支タイプ', '大項目', '小項目',
      `${monthOf(-3).getMonth() + 1}月`, `${twoBefore.getMonth() + 1}月`, `${monthOf(-1).getMonth() + 1}月`, '今月',
    ]);
    await expect(page.locator('#tab-container')).not.toContainText('現金収支額');
    await expect(page.locator('#tab-container')).not.toContainText('クレジット収支額');

    // シードの前々月の食料品は 1 日の 1,500 円だけ。3 か月前には記録がない。
    const foodCells = table.getByRole('row').filter({ hasText: '食料品' }).locator('td');
    await expect(foodCells).toHaveCount(4);
    await expect(foodCells.nth(0)).toHaveText('0 円');
    await expect(foodCells.nth(1)).toHaveText('-1,500 円');

    // 合計の行も同じ 4 列で閉じる。
    await expect(table.locator('tfoot tr').last().locator('td')).toHaveCount(4);

    await foodCells.nth(1).getByRole('link').click();

    await expect(page).toHaveURL(new RegExp(`begin_date=${formatMonth(twoBefore)}-01`));
    await expect(page.getByRole('cell', { name: '前々月の食料品', exact: true })).toHaveCount(1);
    await expect(page.getByRole('cell', { name: '前月の食料品', exact: true })).toHaveCount(0);
  });

  /**
   * 今月の欄には前月からの増減を矢印で添える。向きは額の大きさ (支出なら
   * 使った額)、色は家計にとっての良し悪し。同額なら出さない。
   *
   * シードの今月と前月: 食料品 3,000 円と 2,000 円 (増)、日用品 1,000 円と
   * 0 円 (増)、家賃 0 円と 80,000 円 (減)、給与はどちらも 250,000 円 (同額)。
   * 当月は前月も今日で切るが、前月の記録はどれも 1 日なので入る。
   */
  test('今月の欄に前月からの増減が矢印で出る', async ({ page }) => {
    await page.goto(`/summary/monthly?date_month=${formatMonth(new Date())}`);

    const table = reportTable(page);
    const currentCell = (name) => table.getByRole('row').filter({ hasText: name }).locator('td').last();

    await expect(currentCell('食料品')).toBeVisible();

    // 今月の食料品は他のスペック (dashboard) が行を足すので、差額は決め打ち
    // しない。足されるのは支出だけなので、増えた向きは変わらない。差額の
    // 文言は誰も触らない日用品と家賃で見る。
    const food = currentCell('食料品').locator('.change');
    await expect(food).toHaveAttribute('title', /^前月より \+[0-9,]+ 円$/);
    await expect(food.locator('.bi-arrow-up')).toHaveCount(1);
    // 支出が増えたのは家計に悪い向き。赤で出る。
    await expect(food).toHaveCSS('color', 'rgb(236, 87, 72)');
    // 色と向きだけに頼らない。読み上げ用の文字を持つ。
    await expect(food).toContainText('前月より増');

    await expect(currentCell('日用品').locator('.change')).toHaveAttribute('title', '前月より +1,000 円');

    // 支出が減ったのは良い向き。下向きの緑。今月が 0 円でも比べる。
    const rent = currentCell('家賃').locator('.change');
    await expect(rent).toHaveAttribute('title', '前月より -80,000 円');
    await expect(rent.locator('.bi-arrow-down')).toHaveCount(1);
    await expect(rent).toHaveCSS('color', 'rgb(60, 141, 80)');

    await expect(currentCell('給与').locator('.change')).toHaveCount(0);

    // 矢印は今月の欄だけ。
    await expect(table.locator('td .change')).toHaveCount(3);
    await expect(table).not.toContainText('▲');
    await expect(table).not.toContainText('▼');

    // 矢印があっても、金額の右端は他の行と揃う。
    const rightEdges = await table.locator('tbody tr').evaluateAll((rows) => rows
      .map((row) => row.querySelector('td:last-child .money'))
      .filter(Boolean)
      .map((money) => Math.round(money.getBoundingClientRect().right)));
    expect(new Set(rightEdges).size).toBe(1);
  });

  /**
   * 表は画面の高さに合わせたスクロール枠に入り、行が多いと枠の下端で切れる。
   * 注記がそのすぐ下に付くと表の続きに読めるので、枠の下端から 12px 空ける。
   * 画面を低くして、本番のように表が枠で切れる状態で測る。
   */
  test('今日で切った期間の注記が表の枠から離れている', async ({ page }) => {
    // 月の 1 日に走らせると、比べる月はどれも 1 日だけで切られて注記が出る。
    // 月末だと丸ごとになって出ないので、そのときは測るものがない。
    await page.setViewportSize({ width: 1280, height: 480 });
    await page.goto(`/summary/monthly?date_month=${formatMonth(new Date())}`);
    await expect(reportTable(page).getByRole('row').filter({ hasText: '食料品' })).toBeVisible();

    const note = page.locator('.cut-day-note');
    test.skip(await note.count() === 0, '今日は比べる月がどれも丸ごとで、注記が出ない');

    const gap = await note.evaluate((node) => {
      const range = document.createRange();
      range.selectNodeContents(node);

      return range.getBoundingClientRect().top - document.querySelector('#tab-container').getBoundingClientRect().bottom;
    });

    expect(gap).toBeGreaterThanOrEqual(12);

    // 文字は表の本文と同じ大きさ。.note の 0.8em では小さすぎた。
    const sizes = await note.evaluate((node) => [
      getComputedStyle(node).fontSize,
      getComputedStyle(document.querySelector('#tab-container tbody td')).fontSize,
    ]);
    expect(sizes[0]).toBe(sizes[1]);
  });

  /**
   * 日付範囲で絞っても 4 つの期間を並べる。範囲を月単位でずらした期間で、
   * 見出しには期間を書く (今月 1 日〜今日なら、その左に前月以前の 1 日〜同じ日)。
   * 増減の矢印も前月の同じ期間と比べて出る。
   *
   * シードの前月の家賃 80,000 円は 1 日なので、どの日に走らせても前月の
   * 欄に入り、今月の欄では減って出る。
   */
  test('日付範囲でも前月以前の同じ期間が並ぶ', async ({ page }) => {
    const today = new Date();
    const day = today.getDate();
    const label = (offset) => {
      const month = new Date(today.getFullYear(), today.getMonth() + offset, 1);
      const lastDay = new Date(month.getFullYear(), month.getMonth() + 1, 0).getDate();
      const endDay = Math.min(day, lastDay);
      const m = month.getMonth() + 1;

      return endDay === 1 ? `${m}/1` : `${m}/1〜${m}/${endDay}`;
    };

    await page.goto(`/summary/monthly?begin_date=${formatDate(new Date(today.getFullYear(), today.getMonth(), 1))}&end_date=${formatDate(today)}`);

    const table = reportTable(page);
    await expect(table.getByRole('row').filter({ hasText: '家賃' })).toBeVisible();

    const headings = await page.locator('#tab-container thead').first().locator('th')
      .evaluateAll((cells) => cells.map((cell) => cell.textContent.trim()));
    expect(headings).toEqual(['収支タイプ', '大項目', '小項目', label(-3), label(-2), label(-1), label(0)]);

    const rentCells = table.getByRole('row').filter({ hasText: '家賃' }).locator('td');
    await expect(rentCells).toHaveCount(4);
    await expect(rentCells.nth(2)).toHaveText('-80,000 円');
    await expect(rentCells.nth(3).locator('.change')).toHaveAttribute('title', '前月より -80,000 円');
  });

  /**
   * 日付範囲の見出しは月の名前より長い。最も長くなる「11/30〜12/31」でも、
   * md の幅で 1 行に収まること。折り返すと見出しの行だけが高くなる。
   */
  test('日付範囲の見出しが md の幅でも 1 行に収まる', async ({ page }) => {
    await page.setViewportSize({ width: 768, height: 900 });
    await page.goto('/summary/monthly?begin_date=2025/12/31&end_date=2026/01/30');

    const headings = page.locator('#tab-container thead').first().locator('th');
    await expect(headings).toHaveCount(7);
    await expect(headings.nth(3)).toHaveText('9/30〜10/30');

    // 実際の見出しを、最も長い文字に差し替えて測る。
    const heights = await headings.evaluateAll((cells) => cells.slice(3).map((cell) => {
      cell.textContent = '11/30〜12/31';
      const range = document.createRange();
      range.selectNodeContents(cell);

      return range.getClientRects().length;
    }));

    expect(heights.every((lines) => lines === 1)).toBe(true);
  });

  /**
   * 4 つの金額の列は同じ幅で、7 桁の額がどれにも収まる。狭い md 幅で測る。
   * 今月の欄は増減の矢印と並べて測る。
   */
  test('金額の 4 列が同じ幅で、md の幅でも 7 桁が収まる', async ({ page }) => {
    await page.setViewportSize({ width: 768, height: 900 });
    await page.goto(`/summary/monthly?date_month=${formatMonth(new Date())}`);

    const cells = reportTable(page).getByRole('row').filter({ hasText: '食料品' }).locator('td');
    await expect(cells.nth(3)).toContainText('円');

    const widths = await cells.evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().width));
    // 幅は列の指定どおりにはならず、表の自動レイアウトが中身の長さで
    // 少し配り直す。シードでは 3 か月前の欄が「0 円」と短く、他より狭く
    // 出る。見出しに「6日まで」を添えていたころは 1.6px、見出しが月の名前
    // だけになって中身の差が効くようになり 2.3px。見た目に揃って見える
    // 3px までを許す。
    expect(Math.max(...widths) - Math.min(...widths)).toBeLessThanOrEqual(3);

    for (const index of [0, 1, 2, 3]) {
      const fits = await cells.nth(index).evaluate((node) => {
        const money = node.querySelector('.money');
        money.replaceChildren('-1,234,567 ', money.querySelector('.unit'));

        const style = getComputedStyle(node);
        const content = node.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
        const icon = node.querySelector('.change');
        const iconWidth = icon ? icon.getBoundingClientRect().width : 0;

        // 入りきらなければ金額が矢印の下へ落ち、高さが 1 行分を超える。
        return { money: money.getBoundingClientRect().width, iconWidth, content, oneLine: money.getBoundingClientRect().top - node.getBoundingClientRect().top < 20 };
      });

      expect(fits.money + fits.iconWidth).toBeLessThanOrEqual(fits.content);
      expect(fits.oneLine).toBe(true);
    }
  });

  /**
   * 率 (+15%) から額 (-1,234,567 円) に変わって欄の文字が長くなった。
   * 金額は折り返さない (.money) ので、入りきらないと列が押し広げられ、
   * 隣の列が縮む。シードの額は小さいので、7 桁の額を欄へ入れて測る。
   *
   * セルの scrollWidth は見ない。表のセルははみ出さずに自分が広がるため、
   * 入りきらなくても差は 0 のまま出る。
   */
  test('前月の欄に 7 桁の額が収まる', async ({ page }) => {
    await page.goto(`/summary/monthly?date_month=${formatMonth(new Date())}`);

    const cell = reportTable(page).getByRole('row').filter({ hasText: '食料品' }).locator('td').nth(2);
    await expect(cell).toContainText('円');

    const columnWidths = () => cell.evaluate((node) => Array.from(node.parentNode.children)
      .map((child) => Math.round(child.getBoundingClientRect().width)));
    const before = await columnWidths();

    const fits = await cell.evaluate((node) => {
      const money = node.querySelector('.money');
      money.replaceChildren('-1,234,567 ', money.querySelector('.unit'));

      const style = getComputedStyle(node);
      const content = node.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);

      return money.getBoundingClientRect().width <= content;
    });

    expect(fits).toBe(true);
    expect(await columnWidths()).toEqual(before);
  });

  test('月別集計の構成グラフが描画される', async ({ page }) => {
    await page.goto(`/summary/monthly?date_month=${formatMonth(new Date())}`);

    await page.getByRole('tab', { name: '支出構成グラフ' }).click();

    const chart = page.locator('[id^="balance_type_"]').last();
    await expect(chart.locator('svg')).toBeVisible();
  });

  test('年別集計の推移グラフが描画される', async ({ page }) => {
    const year = new Date().getFullYear();

    await page.goto(`/summary/yearly?begin_year=${year - 2}&end_year=${year}&output_type=2`);

    await page.getByRole('tab', { name: '推移グラフ' }).click();

    // Highcharts が SVG を描くまで待つ。「データがありません。」で止まる場合は
    // JSON エンドポイントか描画のどちらかが壊れている。
    const chart = page.locator('#yearly_trend_chart');
    await expect(chart.locator('svg')).toBeVisible();
    await expect(chart).not.toContainText('データがありません。');
  });

  /**
   * リセットはラジオにも val("") を掛けていた。選択は外れず、3 つの
   * value 属性が空になるので、そのあと「含む」を選んで検索しても
   * credit_flag= が送られ、絞り込まれなかった。
   */
  test('日別集計の詳細検索はリセットのあともクレジットで絞れる', async ({ page }) => {
    await page.goto('/summary/daily');
    await page.getByText('詳細検索').click();

    const modal = page.locator('#search_modal');
    await modal.getByRole('button', { name: 'リセット' }).click();
    await expect(modal.getByLabel('全て')).toBeChecked();

    await modal.getByLabel('含む', { exact: true }).check();
    await modal.getByRole('button', { name: '検索' }).click();

    await expect(page).toHaveURL(/[?&]credit_flag=1(&|$)/);
  });

  /**
   * リセットのセレクタがモーダルに閉じていなかったころは、画面中の
   * テキスト入力とセレクトを全て空にしていた。ヘッダーの検索欄が消え、
   * 推移グラフの絞り込みは change が起きないまま「すべて」に変わり、
   * セレクトとグラフが食い違った。
   */
  test('年別集計の詳細検索のリセットはモーダルの外を変えない', async ({ page }) => {
    const year = new Date().getFullYear();

    await page.goto(`/summary/yearly?begin_year=${year - 2}&end_year=${year}&output_type=2&keyword=E2E&tab=line-chart`);

    const header = page.getByPlaceholder('キーワード');
    const trend = page.locator('#trend_balance_type');
    await expect(header).toHaveValue('E2E');
    await expect(trend).toBeVisible();

    const before = await trend.inputValue();

    await page.getByText('詳細検索').click();

    const modal = page.locator('#search_modal');
    await expect(modal.getByLabel('場所・用途')).toHaveValue('E2E');

    await modal.getByRole('button', { name: 'リセット' }).click();

    await expect(modal.getByLabel('場所・用途')).toHaveValue('');
    await expect(header).toHaveValue('E2E');
    await expect(trend).toHaveValue(before);
  });

  /**
   * ツールチップは同じ目盛りの小項目を全て並べる。どれを指しているのか
   * 分かるよう、カーソルが捉えた小項目だけ濃い太字にし、残りは薄くしている。
   */
  /**
   * 横軸のラベルは、収まる数ではなく「24 個」という決め打ちで間引いていた。
   * 24 個入るかどうかは幅の側の話で、入らないときは黙って重なる。20 年分では
   * 右端の 2 つが 14px 食い込み、1280px 幅では 23 個すべてが地続きに見えていた。
   *
   * 端末ごとに幅が違うので、個数ではなく実際のすき間を測る。
   */
  test('推移グラフの横軸ラベルが重ならない', async ({ page }) => {
    // 20 年分を作る。シードは 2 年分しか持たないため応答を差し替える。
    await page.route('**/summary/yearly/line-chart-data*', (route) => {
      const labels = [];
      const data = [];
      let y = 2006;
      let m = 7;

      for (let i = 0; i < 243; i++) {
        labels.push(`${y}/${String(m).padStart(2, '0')}`);
        data.push(100000 + i * 100);

        if (++m > 12) {
          m = 1;
          y += 1;
        }
      }

      return route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({ labels, series: [{ name: '交際費', data }] }),
      });
    });

    await page.goto('/summary/yearly?begin_year=2006&end_year=2026&output_type=2');
    await page.getByRole('tab', { name: '推移グラフ' }).click();
    await expect(page.locator('#yearly_trend_chart svg')).toBeVisible();

    const gap = await page.locator('#yearly_trend_chart').evaluate((node) => {
      // 間引かれたラベルも要素としては残るので、見えているものだけを測る。
      const boxes = [...node.querySelectorAll('.highcharts-xaxis-labels text')]
        .filter((text) => {
          const style = getComputedStyle(text);

          return style.visibility !== 'hidden' && parseFloat(style.opacity) > 0.01;
        })
        .map((text) => text.getBoundingClientRect())
        .sort((a, b) => a.left - b.left);

      let worst = Infinity;

      for (let i = 1; i < boxes.length; i++) {
        worst = Math.min(worst, boxes[i].left - boxes[i - 1].right);
      }

      return { count: boxes.length, worst };
    });

    expect(gap.count).toBeGreaterThan(2);
    // 直したあとの実測は 14.3px。隣と地続きに見えない幅として 8px を下限にする。
    expect(gap.worst).toBeGreaterThan(8);
  });

  test('推移グラフは指している小項目だけを立たせる', async ({ page }) => {
    const year = new Date().getFullYear();

    await page.goto(`/summary/yearly?begin_year=${year - 2}&end_year=${year}&output_type=2`);
    await page.getByRole('tab', { name: '推移グラフ' }).click();
    await expect(page.locator('#yearly_trend_chart svg')).toBeVisible();

    // 「すべて」にして、支出と収入の小項目を同じグラフへ並べる。行が 1 つしか
    // 出ないツールチップでは、濃さの違いを比べられない。
    await page.selectOption('#trend_balance_type', '');
    await expect(page.locator('#yearly_trend_chart svg')).toBeVisible();

    // 最も多くの小項目が値を持つ目盛りを選ぶ。
    const target = await chartEvaluate(page, (chart) => {
      const counts = chart.xAxis[0].categories.map(
        (label, index) => chart.series.filter((s) => s.points[index] && s.points[index].y !== null).length
      );
      const index = counts.indexOf(Math.max(...counts));
      const point = chart.series.find((s) => s.points[index] && s.points[index].y !== null).points[index];
      const box = chart.container.getBoundingClientRect();

      return { x: box.left + chart.plotLeft + point.plotX, y: box.top + chart.plotTop + point.plotY };
    });

    // 一度離れた場所を通す。いきなり点の上へ跳ぶと mousemove が届かない。
    await page.mouse.move(target.x - 60, target.y - 60);
    await page.mouse.move(target.x, target.y);

    await expect
      .poll(() => chartEvaluate(page, (chart) => (chart.hoverPoint ? chart.hoverPoint.series.name : null)))
      .not.toBeNull();

    // 小項目名を持つ行だけを見る。先頭の丸と日付は対象外。
    const rows = await chartEvaluate(page, (chart) => {
      const hovered = chart.hoverPoint.series.name;

      return Array.from(chart.tooltip.label.text.element.querySelectorAll('tspan'))
        .filter((node) => chart.series.some((s) => node.textContent.startsWith(s.name)))
        .map((node) => ({
          hovered: node.textContent.startsWith(hovered),
          weight: getComputedStyle(node).fontWeight,
          opacity: Number(getComputedStyle(node).fillOpacity),
        }));
    });

    expect(rows.length).toBeGreaterThan(1);

    const hovered = rows.find((row) => row.hovered);

    expect(hovered.weight).toBe('700');
    expect(hovered.opacity).toBe(1);

    for (const row of rows.filter((entry) => !entry.hovered)) {
      expect(row.weight).toBe('400');
      expect(row.opacity).toBeLessThan(1);
    }
  });

  /**
   * Highcharts 13 は配色を light-dark() で選ぶ。OS が暗色設定のブラウザだと
   * グラフだけ黒くなり、明色のページの中で浮く。
   */
  test('ブラウザが暗色設定でもグラフは明色のまま', async ({ page }) => {
    await page.emulateMedia({ colorScheme: 'dark' });

    const year = new Date().getFullYear();

    await page.goto(`/summary/yearly?begin_year=${year - 2}&end_year=${year}&output_type=2`);
    await page.getByRole('tab', { name: '推移グラフ' }).click();

    const background = page.locator('#yearly_trend_chart .highcharts-background');
    await expect(background).toBeAttached();

    await expect
      .poll(() => background.evaluate((node) => getComputedStyle(node).fill))
      .toBe('rgb(255, 255, 255)');
  });

  test('年別集計の集計表に過去の年が並ぶ', async ({ page }) => {
    const year = new Date().getFullYear();

    await page.goto(`/summary/yearly?begin_year=${year - 2}&end_year=${year}&output_type=2`);

    await expect(page.locator('#tabs')).toContainText(String(year));
    await expect(page.locator('#tabs')).toContainText(String(year - 1));
  });

  /**
   * 年別集計のキーワードは、詳細検索で指定してタブの URL へ乗り、集計表と
   * 推移グラフの両方に効く。どちらか片方へ渡し忘れると、同じ検索条件のまま
   * 表とグラフに別の小項目が並ぶ。当たり方そのものは PHPUnit が見ているので、
   * ここは画面から指定した値が両方のタブまで届くか。
   *
   * 小項目の見出しは検索条件に関わらず全て並ぶ (利用者の持ち物の一覧なので)。
   * 絞り込めたかどうかは合計で見る。シードで場所が「E2E スーパー」なのは
   * 食料品だけなので、収入の側は 0 円になる。
   */
  test('年別集計をキーワードで絞り込める', async ({ page }) => {
    const year = new Date().getFullYear();

    const totals = () => reportTable(page)
      .locator('tfoot td')
      .evaluateAll((cells) => cells.slice(-3).map((cell) => cell.innerText.trim()));

    await page.goto(`/summary/yearly?begin_year=${year - 2}&end_year=${year}&output_type=2`);
    await reportTable(page).waitFor();

    const [, incomeBefore] = await totals();
    expect(incomeBefore).not.toBe('0 円');

    await page.getByText('詳細検索').click();
    await page.getByLabel('場所・用途').fill('E2E スーパー');

    // 帯の検索ボタンも「検索」なので、モーダルの中へ絞る。
    await page.locator('#search_modal').getByRole('button', { name: '検索' }).click();

    await expect(page).toHaveURL(/keyword=/);
    await reportTable(page).waitFor();

    const [expenseAfter, incomeAfter] = await totals();
    expect(incomeAfter).toBe('0 円');
    expect(expenseAfter).not.toBe('0 円');

    // 推移グラフも同じ条件で読む。系列は大項目なので、残るのは生活費だけ。
    await page.getByRole('tab', { name: '推移グラフ' }).click();
    await expect(page.locator('#yearly_trend_chart svg')).toBeVisible();

    const series = await chartEvaluate(page, (chart) => chart.series.map((entry) => entry.name));
    expect(series).toEqual(['生活費']);

    // 詳細検索を開き直すと、指定した語が残っていること。
    await page.getByText('詳細検索').click();
    await expect(page.getByLabel('場所・用途')).toHaveValue('E2E スーパー');
  });
});
