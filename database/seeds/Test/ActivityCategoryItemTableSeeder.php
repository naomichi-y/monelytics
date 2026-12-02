<?php
namespace Seeds\Test;

use DB;

use Illuminate\Database\Seeder;

use App\Models\ActivityCategoryItem;

class ActivityCategoryItemTableSeeder extends Seeder {
    const TYPE_VARIABLE_EXPENSE_CREDIT_ENABLE = 1;
    const TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE = 2;
    const TYPE_VARIABLE_INCOME_CREDIT_ENABLE = 3;
    const TYPE_VARIABLE_INCOME_CREDIT_DISABLE = 4;
    const TYPE_CONSTANT_EXPENSE_CREDIT_ENABLE = 5;
    const TYPE_CONSTANT_EXPENSE_CREDIT_DISABLE = 6;
    const TYPE_CONSTANT_INCOME_CREDIT_ENABLE = 7;
    const TYPE_CONSTANT_INCOME_CREDIT_DISABLE = 8;

    public function run()
    {
        DB::table('activity_category_items')->truncate();

        $ids = [
            self::TYPE_VARIABLE_EXPENSE_CREDIT_ENABLE,
            self::TYPE_VARIABLE_EXPENSE_CREDIT_DISABLE,
            self::TYPE_VARIABLE_INCOME_CREDIT_ENABLE,
            self::TYPE_VARIABLE_INCOME_CREDIT_DISABLE,
            self::TYPE_CONSTANT_EXPENSE_CREDIT_ENABLE,
            self::TYPE_CONSTANT_EXPENSE_CREDIT_DISABLE,
            self::TYPE_CONSTANT_INCOME_CREDIT_ENABLE,
            self::TYPE_CONSTANT_INCOME_CREDIT_DISABLE
        ];

        $types = [
            ActivityCategoryTableSeeder::TYPE_VARIABLE_EXPENSE,
            ActivityCategoryTableSeeder::TYPE_VARIABLE_INCOME,
            ActivityCategoryTableSeeder::TYPE_CONSTANT_EXPENSE,
            ActivityCategoryTableSeeder::TYPE_CONSTANT_INCOME,
        ];

        // 並びは上の定数と揃える (大項目ごとに ENABLE、DISABLE の順)。逆に
        // 作っていたころは 8 つの定数すべてで名前と credit_flag が食い違い、
        // 定数を信じて振っている収支のクレジット区分も小項目と逆になっていた。
        $index = 1;
        foreach ($types as $type) {
            $activity_category_items = [
                [
                    'id' => $index++,
                    'activity_category_id' => $type,
                    'user_id' => 1,
                    'item_name' => 'test',
                    'credit_flag' => ActivityCategoryItem::CREDIT_FLAG_ENABLE,
                    'sort_order' => 1
                 ],
                 [
                    'id' => $index++,
                    'activity_category_id' => $type,
                    'user_id' => 1,
                    'item_name' => 'test',
                    'credit_flag' => ActivityCategoryItem::CREDIT_FLAG_DISABLE,
                    'sort_order' => 2
                ]
            ];

            foreach ($activity_category_items as $activity_category_item) {
                ActivityCategoryItem::create($activity_category_item);
            }
        }
    }
}
