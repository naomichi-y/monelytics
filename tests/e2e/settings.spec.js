// @ts-check
const { test, expect } = require('@playwright/test');
const { login, marker } = require('./helpers');

/**
 * 大項目を 1 つ作り、その行を返す。
 *
 * 設定のテストはシードの大項目・小項目に触れない。書き換えると、月別集計や
 * ダッシュボードのテストが前提にしている並びと件数が変わるため。固定支出で
 * 作るのは、変動収支だとダッシュボードのかんたん入力の選択肢にまで出るから。
 *
 * @param {import('@playwright/test').Page} page
 * @param {string} name
 */
async function createCategory(page, name) {
  await page.goto('/settings/activityCategory');
  await page.getByText('大項目の登録').click();

  const modal = page.getByRole('dialog').filter({ hasText: '大項目の登録' });
  await modal.getByLabel('大項目名').fill(name);
  await modal.getByLabel('固定収支').check();
  await modal.getByLabel('支出').check();
  await modal.getByRole('button', { name: '登録' }).click();

  // 登録に成功すると画面ごと読み直される。
  await expect(categoryRow(page, name)).toHaveCount(1);
}

/**
 * @param {import('@playwright/test').Page} page
 * @param {string} name
 */
function categoryRow(page, name) {
  return page.locator('tr[data-id]').filter({ hasText: name });
}

/**
 * 大項目を消す。小項目は連鎖して消える。
 *
 * @param {import('@playwright/test').Page} page
 * @param {string} name
 */
async function deleteCategory(page, name) {
  await page.goto('/settings/activityCategory');

  // 二重登録を見るテストは、失敗すると同じ名前の行を複数残す。
  for (let count = await categoryRow(page, name).count(); count > 0; count--) {
    await categoryRow(page, name).first().getByRole('button', { name: '削除' }).click();
    await page.locator('#delete-modal').getByRole('button', { name: '削除' }).click();
    await expect(categoryRow(page, name)).toHaveCount(count - 1);
  }
}

test.describe('項目の管理', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
  });

  /**
   * 登録モーダルのハンドラは document に束ねてあり、閉じても外れなかった。
   * モーダルは開くたびにスクリプトごと取り直すので、開き直した回数だけ
   * 送信が重なる。大項目名に一意制約はなく、同じ大項目がそのまま 2 件できた。
   *
   * ボタンと Enter は別のハンドラなので両方を見る。
   */
  for (const how of ['ボタン', 'Enter']) {
    test(`登録モーダルを開き直しても ${how} で 1 件だけ登録される`, async ({ page }) => {
      const category = marker('E2E-ONCE');

      await page.goto('/settings/activityCategory');

      const modal = page.getByRole('dialog').filter({ hasText: '大項目の登録' });

      await page.getByText('大項目の登録').click();
      // キャンセルは aria-hidden を持ち、role では引けない。
      await modal.getByText('キャンセル').click();
      // 閉じたモーダルは取り除かれる。残っている間に開くと 2 つ重なる。
      await expect(modal).toHaveCount(0);

      await page.getByText('大項目の登録').click();
      await modal.getByLabel('固定収支').check();
      await modal.getByLabel('支出').check();
      await modal.getByLabel('大項目名').fill(category);

      try {
        if (how === 'Enter') {
          await modal.getByLabel('大項目名').press('Enter');
        } else {
          await modal.getByRole('button', { name: '登録' }).click();
        }

        await expect(categoryRow(page, category).first()).toBeVisible();

        // 2 本目の POST は読み直しと競うので、読み直してから数える。
        await page.reload();
        await expect(categoryRow(page, category)).toHaveCount(1);
      } finally {
        await deleteCategory(page, category);
      }
    });
  }

  /**
   * 用途は textarea で、改行を入れられる。一覧は nl2br(e()) の結果を {{ }} で
   * 出していたため二重に逃げ、改行が「<br />」という文字のまま見えていた。
   * 逃がすのをやめた側で、入力した HTML が生きていないことも一緒に見る。
   */
  test('用途の改行は改行として出て、タグは文字のまま出る', async ({ page }) => {
    const category = marker('E2E-CONTENT');

    await page.goto('/settings/activityCategory');
    await page.getByText('大項目の登録').click();

    const modal = page.getByRole('dialog').filter({ hasText: '大項目の登録' });
    await modal.getByLabel('大項目名').fill(category);
    await modal.getByLabel('用途').fill('1 行目\n<b>2 行目</b>');
    await modal.getByLabel('固定収支').check();
    await modal.getByLabel('支出').check();
    await modal.getByRole('button', { name: '登録' }).click();

    try {
      const cell = categoryRow(page, category).locator('td').nth(1);

      await expect(cell.locator('br')).toHaveCount(1);
      await expect(cell).not.toContainText('<br');
      await expect(cell.locator('b')).toHaveCount(0);
      await expect(cell).toContainText('<b>2 行目</b>');
    } finally {
      await deleteCategory(page, category);
    }
  });

  /**
   * モーダルの JS は #credit_flag を読んでいたが、チェックボックスの id は
   * credit_flag_use だった。見つからない要素の prop() は undefined なので、
   * 登録でも編集でも常に 0 が送られていた。編集は、チェックの入った状態で
   * 開いて「更新」を押すだけで外れた。
   *
   * サーバは送られた値をそのまま保存するため、PHPUnit では捕まらない。
   * 壊れていたのは HTML の id と JS のセレクタの継ぎ目のほう。
   */
  test('小項目のクレジットカードの指定が登録と編集で保存される', async ({ page }) => {
    const category = marker('E2E-CREDIT');
    const item = `${category}-ITEM`;

    await createCategory(page, category);

    try {
      await categoryRow(page, category).getByRole('button', { name: '小項目の確認' }).click();
      await page.getByText('小項目の登録').click();

      const createModal = page.getByRole('dialog').filter({ hasText: '小項目の登録' });
      await createModal.getByLabel('小項目名').fill(item);
      await createModal.getByLabel('使用').check();
      await createModal.getByRole('button', { name: '登録' }).click();

      const row = page.locator('tr[data-id]').filter({ hasText: item });
      await expect(row).toHaveCount(1);

      // 保存された値は、編集モーダルが開いたときのチェックで見る。
      await row.getByRole('button', { name: '編集' }).click();

      const editModal = page.getByRole('dialog').filter({ hasText: '小項目の編集' });
      await expect(editModal.getByLabel('使用')).toBeChecked();

      // 何も変えずに更新しても外れないこと。
      await editModal.getByRole('button', { name: '更新' }).click();
      await expect(editModal).toHaveCount(0);

      await row.getByRole('button', { name: '編集' }).click();
      await expect(editModal.getByLabel('使用')).toBeChecked();
    } finally {
      await deleteCategory(page, category);
    }
  });
});
