<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 利用者で絞る列に索引を張る。
 *
 * 画面の問い合わせはほぼ全て user_id で絞るが、どの表にも索引がなかった。
 * 本番では activity_categories (約 28 万行) を月別集計のたびに全件読んで
 * おり、集計 1 回が約 67ms かかっていた。集計表が 4 か月を並べるように
 * なって 1 画面で 4 回走り、遅さが目に見えるようになった。
 *
 * activities は利用者と日付を組にする。月別・日別の集計はどちらも
 * 「この利用者のこの期間」で引き、月の一覧 (getMonthList) は利用者の
 * 全行を日付で束ねる。日付だけの索引は既にあるが、利用者で絞れないため
 * 他人の同じ期間の行まで読んでいた。
 *
 * 小項目の activity_category_id は、本番には手で張った索引 (名前は test)
 * があり、migration から作った DB にはない。同じ列に 2 つ張らないよう、
 * その列で始まる索引がないときだけ張る。
 *
 * 索引を足すだけなので、適用の前後どちらのコードでも動く。
 *
 * 途中まで通った状態から再実行できるようにしてある。本番では activities の
 * 索引を張ったところで activity_categories が落ちた (@see up)。
 */
return new class extends Migration
{
    public function up(): void
    {
        // 本番の activity_categories は 2015 年に作られたままで、timestamp 列の
        // 既定値が '0000-00-00 00:00:00' になっている。Laravel の strict 接続
        // では、索引を足すだけの ALTER TABLE も表の定義ごと検証され、
        // 「Invalid default value」で落ちる。改名の migration
        // (2026_09_21_090000) が同じ理由で直したのは、そのとき触った 2 表
        // だけだった。作成時の migration が意図していた CURRENT_TIMESTAMP へ
        // 揃える。新しく作った DB では既にその値なので何も変わらない。
        //
        // users と user_credentials にも同じ既定値が残っているが、ここでは
        // 触らない表なので直さない。ALTER するときに同じ手当てが要る。
        DB::statement(
            'ALTER TABLE `activity_categories`'
                . ' MODIFY `create_date` timestamp NOT NULL DEFAULT current_timestamp(),'
                . ' MODIFY `last_update_date` timestamp NOT NULL DEFAULT current_timestamp()'
        );

        $this->addIndexIfMissing('activities', ['user_id', 'activity_date']);
        $this->addIndexIfMissing('activity_categories', ['user_id']);
        $this->addIndexIfMissing('activity_category_items', ['user_id']);

        if (!$this->hasIndexStartingWith('activity_category_items', 'activity_category_id')) {
            $this->addIndexIfMissing('activity_category_items', ['activity_category_id']);
        }
    }

    public function down(): void
    {
        Schema::table('activities', function(Blueprint $table) {
            $table->dropIndex(['user_id', 'activity_date']);
        });

        Schema::table('activity_categories', function(Blueprint $table) {
            $table->dropIndex(['user_id']);
        });

        // activity_category_id の索引は戻さない。本番のように元から張って
        // あった DB では、どちらで張ったのかを見分けられないため。
        Schema::table('activity_category_items', function(Blueprint $table) {
            $table->dropIndex(['user_id']);
        });
    }

    /**
     * 同じ列の組の索引がまだないときだけ張る。
     *
     * @param string $table
     * @param array $columns
     */
    private function addIndexIfMissing($table, array $columns)
    {
        foreach (Schema::getIndexes($table) as $index) {
            if ($index['columns'] === $columns) {
                return;
            }
        }

        Schema::table($table, function(Blueprint $blueprint) use ($columns) {
            $blueprint->index($columns);
        });
    }

    /**
     * @param string $table
     * @param string $column
     * @return bool
     */
    private function hasIndexStartingWith($table, $column)
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['columns'][0] ?? null) === $column) {
                return true;
            }
        }

        return false;
    }
};
