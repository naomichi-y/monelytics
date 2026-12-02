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
