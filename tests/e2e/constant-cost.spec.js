// @ts-check
const { test, expect } = require('@playwright/test');
const { login, formatMonth } = require('./helpers');

/**
 * 月初を基準に月をずらす。31 日から 1 か月動かすと月が飛ぶため。
 *
 * @param {number} offset
 * @returns {string}
 */
function monthFromNow(offset) {
  const now = new Date();

  return formatMonth(new Date(now.getFullYear(), now.getMonth() + offset, 1));
}

test.describe('固定収支', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
  });

  /**
   * 月を送るボタンは、セレクトの選択肢の中を 1 か月ずつ動き、端で押せなく
   * なる。シードの固定収支は前月の家賃だけなので、選択肢は前月・当月・翌月。
   *
   * 送った先の行が出ていることも見る。セレクトの表示だけが変わって表は
   * 元の月のまま、という壊れ方は URL と選択値では分からない。
   */
  test('前月・翌月で入力する月を行き来できる', async ({ page }) => {
    const previous = monthFromNow(-1);
    const current = monthFromNow(0);
    const next = monthFromNow(1);

    await page.goto('/cost/constant/create');

    const back = page.getByRole('button', { name: '前月' });
    const forward = page.getByRole('button', { name: '翌月' });

    await expect(page.locator('#date_month')).toHaveValue(current);
    await expect(back).toBeEnabled();
    await expect(forward).toBeEnabled();

    await back.click();

    await expect(page).toHaveURL(new RegExp(`date_month=${previous}`));
    await expect(page.locator('#date_month')).toHaveValue(previous);
    await expect(page.locator(`input[name^="content[${previous}]"]`).first()).toBeVisible();
    await expect(page.locator(`input[name^="content[${previous}]"][value="前月の家賃"]`)).toHaveCount(1);
    await expect(back).toBeDisabled();

    await forward.click();
    await expect(page.locator('#date_month')).toHaveValue(current);

    await forward.click();

    await expect(page.locator('#date_month')).toHaveValue(next);
    await expect(page.locator(`input[name^="content[${next}]"]`).first()).toBeVisible();
    await expect(forward).toBeDisabled();
  });

  /**
   * 帯は見出しの横の狭い枠 (col-md-4) に入る。最も狭くなる md の幅でも、
   * ボタンの文言が折り返さず、セレクトの年月が切れないこと。
   */
  test('md の幅でも月の帯が崩れない', async ({ page }) => {
    await page.setViewportSize({ width: 768, height: 900 });
    await page.goto('/cost/constant/create');

    const back = page.getByRole('button', { name: '前月' });
    const forward = page.getByRole('button', { name: '翌月' });
    const select = page.locator('#date_month');

    const [backBox, forwardBox, selectBox] = await Promise.all([
      back.boundingBox(),
      forward.boundingBox(),
      select.boundingBox(),
    ]);

    // 横に並び、高さが 1 行分で揃っている (折り返すと片方だけ高くなる)。
    expect(backBox.y).toBe(forwardBox.y);
    expect(backBox.height).toBe(forwardBox.height);
    expect(backBox.height).toBeLessThan(40);
    expect(backBox.x + backBox.width).toBeLessThanOrEqual(forwardBox.x);

    // 2 つのボタンがセレクトの幅をちょうど分け合う。
    expect(Math.abs(backBox.x - selectBox.x)).toBeLessThanOrEqual(1);
    expect(Math.abs(forwardBox.x + forwardBox.width - (selectBox.x + selectBox.width))).toBeLessThanOrEqual(1);

    // 文言がボタンからはみ出していない。
    for (const button of [back, forward]) {
      expect(await button.evaluate((el) => el.scrollWidth <= el.clientWidth)).toBe(true);
    }

    // 年月 (2026/12 の 7 文字) がセレクトに収まる。矢印の分を除いた幅で測る。
    const fits = await select.evaluate((el) => {
      const canvas = document.createElement('canvas').getContext('2d');
      const style = getComputedStyle(el);

      canvas.font = `${style.fontSize} ${style.fontFamily}`;

      const text = canvas.measureText(el.options[el.selectedIndex].text).width;
      const room = el.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);

      return { text, room };
    });

    expect(fits.text).toBeLessThanOrEqual(fits.room);
  });
});
