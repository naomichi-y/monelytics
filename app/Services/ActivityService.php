<?php
namespace App\Services;

use DateInterval;
use DateTime;

use DB;

use App\Libraries;
use App\Libraries\Condition;
use App\Services;
use App\Models;

class ActivityService
{
    private $activity;
    private $activity_category;
    private $activity_category_item;

    /**
     * コンストラクタ。
     *
     * @param Models\Activity $activity
     * @param Servicss\ActivityCategoryService $activity_category
     * @param Services\ActivityCategoryItemService $activity_category_item
     */
    public function __construct(
        Models\Activity $activity,
        Services\ActivityCategoryService $activity_category,
        Services\ActivityCategoryItemService $activity_category_item)
    {
        $this->activity = $activity;
        $this->activity_category = $activity_category;
        $this->activity_category_item = $activity_category_item;
    }

    /**
     * 変動収支を登録する。
     *
     * @param int $user_id
     * @param array $fields
     * @param array &$errors
     */
    public function createVariableCosts($user_id, array $fields, array &$errors = [])
    {
        $result = false;
        $valid_fields = [];

        if ($this->activity->validateVariableFields($fields, $valid_fields)) {
            foreach ($valid_fields as $name => $value) {
                $value['user_id'] = $user_id;

                $activity_category_item = $this->activity_category_item->find($user_id, $value['activity_category_item_id']);
                $balance_type = $activity_category_item->activityCategory->balance_type;

                $value['amount'] = $this->adjustSignAmount($value['amount'], $balance_type);

                $this->activity->create($value);
            }

            $result = true;

        } else {
            $errors = $this->activity->getErrors();
        }

        return $result;
    }

    /**
     * 金額を収支タイプに合わせてプラス表記、あるいはマイナス表記に変換する。
     *
     * @param int $amount
     * @param int $balance_type
     * @return int
     */
    private function adjustSignAmount($amount, $balance_type)
    {
        // 支出の入力を検知
        if ($balance_type == Models\ActivityCategory::BALANCE_TYPE_EXPENSE) {
            // 入力値がプラス値で登録された場合、マイナス額に変換
            if ($amount > 0) {
                $amount = -$amount;
            }

        // 収入の入力を検知
        } else {
            // 入力値がマイナス値で登録された場合、プラス額に変換
            if ($amount < 0) {
                $amount = -$amount;
            }
        }

        return $amount;
    }

    /**
     * LIKE のメタ文字を打ち消す。
     *
     * 検索語はそのまま LIKE のパターンになるため、'%' や '_' を含む語で
     * 検索すると意図しない行まで一致する ('%' だけで全件、'Q_PROBE' が
     * 'QAPROBE' に一致する)。値自体はクエリビルダが束縛するので、ここで
     * 必要なのはワイルドカードの無効化だけ。
     *
     * エスケープ文字そのものを先に処理しないと、後から付けた '\\' を
     * 二重に潰してしまう。
     *
     * @param string $keyword
     * @return string
     */
    private function escapeLikeWildcards($keyword)
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $keyword);
    }

    /**
     * 場所か用途にキーワードを含む行だけに絞る。
     *
     * 日別集計と年別集計で同じ当たり方をさせるため 1 箇所に置く。画面ごとに
     * 書き直すと、帯の検索で出た行が年別集計では出ない、といった食い違いが出る。
     *
     * 文字列以外は絞り込みなしとして扱う。?keyword[]=x のような指定で配列が
     * 来ると strlen が TypeError を投げ、画面ごと落ちるため。
     *
     * @param Builder $builder
     * @param mixed $keyword
     * @param string $prefix 結合した表の別名 ('a.' など)。単独の表なら空
     * @return void
     */
    private function applyKeyword($builder, $keyword, $prefix = '')
    {
        if (!is_string($keyword) || !strlen($keyword)) {
            return;
        }

        $query_keyword = '%' . $this->escapeLikeWildcards($keyword) . '%';

        $builder->where(function($builder) use ($query_keyword, $prefix) {
            $builder->where($prefix . 'location', 'LIKE', $query_keyword);
            $builder->orWhere($prefix . 'content', 'LIKE', $query_keyword);
        });
    }

    /**
     * 日別集計の結果を取得する。
     *
     * @param int $user_id
     * @param Condition\DailyPaginateCondition $condition
     * @return Illuminate\Pagination\Paginator
     */
    public function getDailyPaginate($user_id, Condition\DailyPaginateCondition $condition)
    {
        $builder = $this->activity->with('activityCategoryItem')
            ->where('user_id', '=', $user_id);

        // 収支タイプ
        if ($condition->cost_type !== null) {
            $builder->whereHas('activityCategoryItem', function($builder) use ($condition) {
                $builder->whereHas('activityCategory', function($builder) use ($condition) {
                    $builder->where('cost_type', '=', $condition->cost_type);
                });
            });
        }

        $builder->activityDate($condition->getDateRange());

        // 小項目
        if (sizeof($condition->activity_category_item_id)) {
            $builder->whereIn('activity_category_item_id', $condition->activity_category_item_id);
        }

        // 場所・内容
        $this->applyKeyword($builder, $condition->keyword);

        if (strlen($condition->location)) {
            $builder->where('location', '=', $condition->location);
        }

        // 金額の範囲は符号を外した額で比べる。支出は DB 上マイナスだが、一覧は
        // それを「-1,000円」と出すだけで、利用者が思い浮かべるのは「1,000 円の
        // 買い物」のほう。符号のまま比べると、支出を絞るのに「-5000 〜 -1000」と
        // 下限と上限を裏返して入れさせることになる。収入と支出の区別は収支
        // タイプ (cost_type) と小項目が既に持っている。
        if ($condition->min_amount !== null) {
            $builder->whereRaw('ABS(amount) >= ?', [$condition->min_amount]);
        }

        if ($condition->max_amount !== null) {
            $builder->whereRaw('ABS(amount) <= ?', [$condition->max_amount]);
        }

        // クレジットカード
        if (strlen($condition->credit_flag)) {
            $builder->where('credit_flag', '=', $condition->credit_flag);
        }

        // 並び順
        $builder->orderBy($condition->sort_field, $condition->sort_type);
        $builder->orderBy('create_date', 'desc');
        // 一括登録した行は create_date まで同じ秒になる。最後を id で決めて
        // おかないと、ページの境目で同じ行が 2 回出たり抜けたりする。
        $builder->orderBy('id', 'desc');

        $total_amount = $builder->sum('amount');

        $paginate = $builder->paginate($condition->limit);
        $paginate->appends($condition->toArray());
        $paginate->total_amount = $total_amount;

        return $paginate;
    }

    /**
     * 収支が発生する年月のリストを取得する。
     *
     * @param int $user_id
     * @param bool $header
     * @return array
     */
    public function getMonthList($user_id, $header = false)
    {
        $array = $this->activity->select(DB::raw('DATE_FORMAT(activity_date, \'%Y-%m\') AS date'))
            ->where('user_id', '=', $user_id)
            ->groupBy('date')
            ->orderBy('date', 'desc')
            ->get()
            ->pluck('date', 'date')
            ->all();

        array_walk($array, function(&$value, $key) {
            $value = str_replace('-', '/', $value);
        });

        if ($header) {
            $array = ['all' => '未指定'] + $array;
        }

        return $array;
    }

    /**
     * 指定した月の前後にある、収支が発生した月を返す。
     *
     * 返すのは getMonthList() の並びにある月に限る。画面のセレクトはその並び
     * しか選択肢に持たないため、暦の上での前月をそのまま返すと、記録のない月
     * ではセレクトが「未指定」へ落ちたまま別の月の集計が出る。記録のない月を
     * 挟んでいるときは、その先にある最も近い月まで飛ぶ。
     *
     * 一覧は呼び出し側から受け取る。画面はセレクトを描くために既に取得して
     * いるため、ここで引き直すと同じ問い合わせを 2 度投げることになる。
     *
     * @param array $month_list getMonthList() の戻り値
     * @param string $date_month 'Y-m' 形式。'all' のように月を指さない値には
     *                           前後がないため、どちらも null を返す
     * @return array ['previous' => 'Y-m'|null, 'next' => 'Y-m'|null]
     */
    public function getAdjacentMonths(array $month_list, $date_month)
    {
        $adjacent = ['previous' => null, 'next' => null];

        if (!$this->isMonth($date_month)) {
            return $adjacent;
        }

        foreach (array_keys($month_list) as $month) {
            // 先頭に付く「未指定」は月を指さない。
            if (!$this->isMonth($month)) {
                continue;
            }

            if ($month > $date_month) {
                // 降順で並んでいるため、最後に残るものが最も近い月になる。
                $adjacent['next'] = $month;
            } else if ($month < $date_month) {
                // 同じく、最初に見つかったものが最も近い月になる。
                $adjacent['previous'] = $month;
                break;
            }
        }

        return $adjacent;
    }

    /**
     * 'Y-m' 形式の月かどうかを判定する。
     *
     * 文字列に倒せない値は月ではないものとして扱う。?date_month[]=x のように
     * 配列が来ると (string) の時点で「Array to string conversion」が例外になり、
     * 月別集計が開けなくなる。
     *
     * @param mixed $value
     * @return bool
     */
    private function isMonth($value)
    {
        if (!is_scalar($value)) {
            return false;
        }

        return preg_match('/\A\d{4}-\d{2}\z/', (string) $value) === 1;
    }

    /**
     * 変動収支データを取得する。
     *
     * @param $user_id
     * @param $activity_id
     * @return Activity
     */
    public function find($user_id, $activity_id)
    {
        return $this->activity
            ->where('user_id', '=', $user_id)
            ->findOrFail($activity_id);
    }

    /**
     * 変動収支データを更新する。
     *
     * 対象レコードも付け替え先の小項目も、必ず $user_id で絞り込んでから
     * 取得する。ID は利用者が自由に送れるため、絞り込まずに取得すると他人の
     * 収支を書き換えられる。
     *
     * @param int $user_id
     * @param int $id
     * @param array $fields
     * @param array &$errors
     * @return bool
     */
    public function update($user_id, $id, array $fields, &$errors = [])
    {
        $result = false;

        if ($this->activity->validate($fields)) {
            $activity = $this->find($user_id, $id);
            $activity->fill($fields);

            $activity_category_item = $this->activity_category_item->find($user_id, $activity->activity_category_item_id);
            $balance_type = $activity_category_item->activityCategory->balance_type;

            $activity->amount = $this->adjustSignAmount($activity->amount, $balance_type);
            $activity->save();

            $result = true;

        } else {
            $errors = $this->activity->getErrors();
        }

        return $result;
    }

    /**
     * 変動収支データを削除する。
     *
     * @param int $user_id
     * @param int $activity_id
     */
    public function delete($user_id, $activity_id)
    {
        $this->activity->where('id', '=', $activity_id)
            ->where('user_id', '=', $user_id)
            ->delete();
    }

    /**
     * 固定収支の入力画面で選べる年月のリストを取得する。
     *
     * 最も古い記録の月から翌月までを、途切れなく新しい順に返す。記録が翌月
     * より先にあれば、そこまで延ばす。
     *
     * 記録のある月だけに絞らない (@see getMonthList)。ここは入力する画面
     * なので、まだ記録のない月こそ開けなければならない。以前は最も新しい
     * 記録の月で打ち切ってから翌月だけを足していたため、入力を 1 か月でも
     * 空けると当月が選択肢から消え、セレクトは翌月を指したまま当月の行が
     * 出ていた。前月・翌月のボタン (@see getAdjacentMonths) もこの並びの
     * 中を動くので、抜けた月へは進めなくなる。
     *
     * 並びは常に降順。getAdjacentMonths は降順を前提に最も近い月を拾う。
     * 以前は翌月を無条件に先頭へ足しており、それより先の記録があると翌月
     * だけが順を外れていた。
     *
     * @param int $user_id
     * @return array ['Y-m' => 'Y/m']
     */
    public function getConstantCostMonthlyList($user_id)
    {
        $builder = $this->activity->where('user_id', '=', $user_id)
            ->whereHas('activityCategoryItem', function($builder) {
                $builder->whereHas('activityCategory', function($builder) {
                    $builder->where('cost_type', '=', Models\ActivityCategory::COST_TYPE_CONSTANT);
                });
            });
        $min_date = $builder->min('activity_date');
        $max_date = $builder->max('activity_date');

        // 月初を基準に動かす。31 日に 1 か月を足すと翌々月へ繰り上がり、
        // 1/31 には 2 月が選択肢から抜けていた。
        $begin = new DateTime(date('Y-m-01'));
        $end = new DateTime(date('Y-m-01') . ' +1 month');

        if ($min_date !== null) {
            $begin = min($begin, new DateTime(date('Y-m-01', strtotime($min_date))));
            $end = max($end, new DateTime(date('Y-m-01', strtotime($max_date))));
        }

        $array = [];

        for ($month = $end; $month >= $begin; $month = (clone $month)->modify('-1 month')) {
            $array[$month->format('Y-m')] = $month->format('Y/m');
        }

        return $array;
    }

    /**
     * 対象年月の固定収支データリストを取得する。
     *
     * @param int $user_id
     * @param string $target_month
     * @return array
     */
    public function getConstantCosts($user_id, $target_month)
    {
        $begin_date = sprintf('%s-01', $target_month);
        $last_day = date('d', strtotime('last day of ' . $target_month));
        $end_date = sprintf('%s-%s', $target_month, $last_day);

        $builder = DB::table('activities AS a')
            ->select(DB::raw('a.id AS activity_id, ac.id AS activity_category_id, ac.category_name, acg.id, DATE_FORMAT(a.activity_date, \'%Y/%m/%d\') AS activity_date, acg.item_name, a.content, acg.credit_flag as default_credit_flag, a.amount, a.credit_flag'))
            ->rightJoin('activity_category_items AS acg', function($join) use($user_id, $begin_date, $end_date)
            {
                // $join(JoinClause)はwhereBetween()をサポートしていないので日付はwhere()で検索
                $join->on('a.activity_category_item_id', '=', 'acg.id')
                    ->where('a.activity_date', '>=', $begin_date)
                    ->where('a.activity_date', '<=', $end_date)
                    // 所有者の条件は ON 側に置く。WHERE へ移すと収支のない行が
                    // 落ちて右外部結合が内部結合になり、まだ入力していない
                    // 小項目が画面から消える。
                    ->where('a.user_id', '=', $user_id)
                    ->whereNull('a.delete_date');
            })
            ->join('activity_categories AS ac', 'acg.activity_category_id', '=', 'ac.id')
            // 結合した表は全て所有者で絞る。大項目だけを絞っていたため、他人の
            // 大項目へぶら下げられた小項目と収支がこの画面に出ていた。
            ->where('acg.user_id', '=', $user_id)
            ->where('ac.user_id', '=', $user_id)
            ->where('ac.cost_type', '=', Models\ActivityCategory::COST_TYPE_CONSTANT)
            // 結合した表は全て論理削除でも絞る。大項目を消すと小項目も連鎖で
            // 消えるが、連鎖は所有者の一致する行にしか及ばない。親だけが
            // 消えた行が 1 つでもあると、消したはずの項目がここへ戻る。
            ->whereNull('acg.delete_date')
            ->whereNull('ac.delete_date')
            ->orderBy('ac.sort_order', 'asc')
            ->orderBy('acg.sort_order', 'asc');

        $result = [];
        $previous_id = null;

        foreach ($builder->get() as $data) {
            if (!isset($result[$data->activity_category_id])) {
                $result[$data->activity_category_id] = [
                    'category_name' => $data->category_name,
                    'activity_category_items' => []
                ];
            }

            $result[$data->activity_category_id]['activity_category_items'][] = $data;
        }

        return $result;
    }

    /**
     * 対象年月の固定収支データを取得する。
     *
     * @param int $user_id
     * @param string $target_month
     * @param int $activity_category_item_id
     * @return Activity
     */
    public function findConstantCost($user_id, $target_month, $activity_category_item_id)
    {
        $begin_date = sprintf('%s-01', str_replace('/', '-', $target_month));
        $last_day = date('d', strtotime('last day of ' . $target_month));
        $end_date = sprintf('%s-%s', $target_month, $last_day);

        $builder = $this->activity->where('user_id', '=', $user_id)
            ->whereBetween('activity_date', [$begin_date, $end_date])
            ->where('activity_category_item_id', '=', $activity_category_item_id)
            // 同じ月に 2 行以上ある小項目が実在する。並びを決めておかないと、
            // どの行を更新するかが実行ごとに変わる。
            ->orderBy('id', 'asc');

        return $builder->first();
    }

    /**
     * 固定収支データを登録、または更新する。
     *
     * @param int $user_id
     * @param array $fields
     * @param array &$errors
     * @return bool
     */
    public function createOrUpdateConstantCosts($user_id, array $fields, array &$errors = [])
    {
        $result = false;
        $valid_fields = [];

        if ($this->activity->validateConstantFields($fields, $valid_fields)) {
            $target_month = key($fields['activity_date']);

            foreach ($valid_fields as $name => $value) {
                $current_constant_cost = $this->findConstantCost($user_id, $target_month, $value['activity_category_item_id']);

                // 対象の固定収支レコードが登録済みの場合、登録済みデータと入力データを比較し、違いがあればレコードを更新する
                if ($current_constant_cost) {
                    $has_diff = false;

                    // データの整形
                    $activity_date = str_replace('/', '-', $value['activity_date']);
                    $balance_type = $current_constant_cost->activityCategoryItem->activityCategory->balance_type;
                    $amount = $this->adjustSignAmount($value['amount'], $balance_type);
                    $value['amount'] = $amount;

                    // 発生日の比較
                    if (strcmp($activity_date, $current_constant_cost->activity_date) !== 0) {
                        $has_diff = true;

                    // 金額の比較
                    } else if (strcmp($amount, $current_constant_cost->amount) !== 0) {
                        $has_diff = true;

                    // 内容の比較
                    } else if (strcmp($value['content'], $current_constant_cost->content) !== 0) {
                        $has_diff = true;

                    // クレジットカード使用状況の比較
                    } else if (strcmp($value['credit_flag'], $current_constant_cost->credit_flag) !== 0) {
                        $has_diff = true;
                    }

                    if ($has_diff) {
                        $this->activity->where('id', '=', $current_constant_cost->id)->update($value);
                    }

                // 固定収支データの新規登録
                } else {
                    $activity_category_item = $this->activity_category_item->find($user_id, $value['activity_category_item_id']);
                    $balance_type = $activity_category_item->activityCategory->balance_type;
                    $amount = $this->adjustSignAmount($value['amount'], $balance_type);

                    $value['user_id'] = $user_id;
                    $value['amount'] = $amount;
                    $value['special_flag'] = Models\Activity::SPECIAL_FLAG_UNUSE;

                    $this->activity->create($value);
                }
            }

            $result = true;

        } else {
            $errors = $this->activity->getErrors();
        }

        return $result;
    }

    /**
     * 月別集計の結果を取得する。
     *
     * @param int $user_id
     * @param Condition\MonthlySummaryCondition $condition
     * @return stdClass
     */
    public function getMonthlySummary($user_id, Condition\MonthlySummaryCondition $condition)
    {
        $date_range = $condition->getDateRange();

        $builder = DB::table('activities AS a')
            ->select(DB::raw('ac.cost_type, ac.id AS activity_category_id, ac.category_name, ac.balance_type, acg.id, acg.item_name, a.credit_flag, IFNULL(SUM(a.amount), 0) AS amount'))
            ->rightJoin('activity_category_items AS acg', function($join) use($user_id, $date_range)
            {
                // @see Activity::getConstantCosts()
                $join->on('a.activity_category_item_id', '=', 'acg.id')
                    ->where('a.user_id', '=', $user_id)
                    ->whereNull('a.delete_date');

                if (strlen($date_range->begin_date)) {
                    $join->where('a.activity_date', '>=', $date_range->begin_date);
                }

                if (strlen($date_range->end_date)) {
                    $join->where('a.activity_date', '<=', $date_range->end_date);
                }
            })
            ->join('activity_categories AS ac', 'acg.activity_category_id', '=', 'ac.id')
            // @see Activity::getConstantCosts() と同じ理由で、結合した表を全て
            // 所有者で絞る。大項目だけでは、他人の大項目へぶら下げられた小項目の
            // 名前と金額がこの集計表に混ざる。
            ->where('acg.user_id', '=', $user_id)
            ->where('ac.user_id', '=', $user_id)
            ->whereNull('acg.delete_date')
            // @see getConstantCosts。大項目の側も絞る。
            ->whereNull('ac.delete_date')
            // ONLY_FULL_GROUP_BY 対策。acg.id は主キーで、以下の列はいずれも
            // acg -> ac の経路で関数従属するため、追加しても group は分割されない。
            ->groupBy('ac.cost_type')
            ->groupBy('acg.id')
            // 画面は現金とクレジットを分けて出さなくなったが、ここは外さない。
            // 収入と支出の振り分けは行ごとの符号で決まるため、まとめると
            // 同じ小項目の現金とクレジットが相殺されてから振り分けられ、
            // 収入合計・支出合計が以前と変わる。
            ->groupBy('a.credit_flag')
            ->groupBy('ac.id')
            ->groupBy('ac.category_name')
            ->groupBy('ac.balance_type')
            ->groupBy('ac.sort_order')
            ->groupBy('acg.item_name')
            ->groupBy('acg.sort_order')
            ->orderBy('ac.cost_type', 'asc')
            ->orderBy('ac.sort_order', 'asc')
            ->orderBy('acg.sort_order', 'asc');

        return $this->calculateMonthlySummary($builder->get()->all());
    }

    /**
     * 月別集計の集計処理を行う。
     *
     * @param array &$data
     * @return array
     */
    private function calculateMonthlySummary(array $data)
    {
        $category_summary = [
            Models\ActivityCategory::COST_TYPE_VARIABLE => [],
            Models\ActivityCategory::COST_TYPE_CONSTANT => []
        ];
        $income_summary = [
            'income_amount' => 0
        ];
        $expense_summary = [
            'expense_amount' => 0
        ];
        $cost_size = [
            Models\ActivityCategory::COST_TYPE_VARIABLE => 0,
            Models\ActivityCategory::COST_TYPE_CONSTANT => 0
        ];

        foreach ($data as $value) {
            // 小項目配列の初期化
            if (!isset($category_summary[$value->cost_type][$value->activity_category_id][$value->id])) {
                $category_summary[$value->cost_type][$value->activity_category_id]['category_name'] = $value->category_name;
                $data = &$category_summary[$value->cost_type][$value->activity_category_id]['data'][$value->id];

                if (!isset($data['item_name'])) {
                    $cost_size[$value->cost_type]++;
                }

                $data['item_name'] = $value->item_name;
                // 前月との増減で、増えたのが良いことか悪いことかを決めるのに使う
                // (@see getMonthOverMonthChanges)。
                $data['balance_type'] = (int) $value->balance_type;

                if (!isset($data['group_amount'])) {
                    $data['group_amount'] = 0;
                }
            }

            // 小項目ごとの合計加算
            $data['group_amount'] += $value->amount;

            // 全小項目の収入加算
            if ($value->amount > 0) {
                $income_summary['income_amount'] += $value->amount;

            // 全小項目の支出加算
            } else {
                $expense_summary['expense_amount'] += $value->amount;
            }
        }

        $summary = [];
        $summary['cost_size'] = $cost_size;
        $summary['category_summary'] = $category_summary;
        $summary['income_summary'] = $income_summary;
        $summary['expense_summary'] = $expense_summary;
        $summary['total_amount'] = $summary['income_summary']['income_amount'] + $summary['expense_summary']['expense_amount'];

        return $summary;
    }

    /**
     * カレンダーを取得する。
     *
     * @param int $user_id
     * @param Condition\BaseDateCondition $condition
     * @return array
     */
    public function getCalendar($user_id, Condition\BaseDateCondition $condition)
    {
        $date_range = $condition->getDateRange();

        if ($date_range->begin_date && $date_range->end_date) {
            $begin_date = sprintf('%s 00:00:00', $date_range->begin_date);
            $end_date = sprintf('%s 23:59:59', $date_range->end_date);

            $builder = DB::table('activities AS a')
                ->select(DB::raw('a.activity_date, SUM(a.amount) AS amount, ac.cost_type'))
                ->join('activity_category_items AS acg', 'a.activity_category_item_id', '=', 'acg.id')
                ->join('activity_categories AS ac', 'acg.activity_category_id', '=', 'ac.id')
                ->where('a.user_id', '=', $user_id)
                ->whereBetween('a.activity_date', [$begin_date, $end_date])
                ->whereNull('a.delete_date')
                // @see getConstantCosts。収支しか絞っておらず、消した小項目や
                // 大項目の収支がカレンダーにだけ残りえた。
                ->whereNull('acg.delete_date')
                ->whereNull('ac.delete_date')
                ->groupBy('a.activity_date')
                ->groupBy('ac.cost_type')
                ->orderBy('a.activity_date', 'asc');

            $array = [];

            // 1日〜月末までの配列を生成
            $calc_date = new DateTime($date_range->begin_date);
            $calc_end_date = new DateTime($date_range->end_date);
            $current = date('Y-m-d');

            while ($calc_date->getTimestamp() <= $calc_end_date->getTimestamp()) {
                $date = $calc_date->format('Y-m-d');
                $array[$date] = [
                    'short_date' => $calc_date->format('j'),
                    'date' => $date,
                    'day' => $calc_date->format('w'),
                    'variable_amount' => 0,
                    'constant_amount' => 0,
                    'holiday' => false,
                    'holiday_name' => null,
                    'current_date' => ($date === $current) ? true : false
                ];

                $calc_date->add(new DateInterval('P1D'));
            }

            // 祝日情報を配列にセット
            $holidays = Libraries\Calendar::getHolidays($condition->date_month);

            foreach ($holidays as $current => $params) {
                $array[$current]['holiday'] = true;
                $array[$current]['holiday_name'] = $params;
            }

            // 収支データを配列にセット
            foreach ($builder->get() as $current) {
                if ($current->cost_type == Models\ActivityCategory::COST_TYPE_VARIABLE) {
                    $array[$current->activity_date]['variable_amount'] = $current->amount;
                } else {
                    $array[$current->activity_date]['constant_amount'] = $current->amount;
                }
            }

            // 週の配列に変換
            $result = [];
            $i = 1;
            $week = ceil($calc_end_date->format('d') / 7);

            foreach ($array as $date => $params) {
                $result[$i][$params['day']] = $params;

                if ($params['day'] == 6) {
                    $i++;
                }
            }
        } else {
            // ビューは sizeof() で件数を見る。PHP 8 では null を渡せないため
            // 空配列を返す (PHP 7 までは sizeof(null) が 0 と警告になっていた)。
            return [];
        }

        return $result;
    }

    /**
     * 月別集計の横に並べる、前月 (または $months_ago か月前) の小項目合計と
     * 収入・支出・合計を返す。
     *
     * 以前は増減率を返していた。元が小さい小項目は率が跳ね上がり (100 円から
     * 300 円で +200%)、額の大きい小項目より目立つ。合計のほうは逆に 1% 未満の
     * 増減が多く、いくら動いたのかが読めない。差額も試したが、支出は画面上
     * 負の額なので、差の符号をどちらへ向けても読み違えが起きる。前月の額
     * そのものを並べれば、向きを決める必要がない。
     *
     * 額は集計表と同じ向き (支出は負) で、getMonthlySummary に前月の期間を
     * 渡して出す。ここで集計を書き直すと、前月の月別集計に出ている数字と
     * 食い違う余地ができる。
     *
     * 当月を見ているときは、前月も今日と同じ日で切る。月末まで経っていない
     * 額を前月の丸ごとと並べると、必ず前月のほうが多く見えるため。それより
     * 前の月も同じ日で切る。並べた欄の日数を揃えないと、横に見比べられない。
     *
     * 詳細検索で日付範囲を指定しているときは、その範囲を月単位でずらした
     * 期間と比べる (12/1〜12/7 なら 11/1〜11/7)。ずらし方は
     * buildRangeComparisonPeriod を参照。
     *
     * 次の場合は比べる期間を決められないので空で返す。
     *  - 「未指定」(全期間) が指定されている
     *  - 日付範囲の片側だけが指定されている、または開始日が終了日より後
     *  - 日付範囲が 1 か月より長い。1 か月ずらした期間が元の範囲と重なり、
     *    同じ収支が 2 つの欄に数えられる
     *
     * 未来の月も比べる。以前は空で返していたが、並べるのは過ぎた月か
     * 見ている月より前の月で、決められない理由はない。予定として先の日付で
     * 入れた収支 (家賃など) を前の月と見比べられる。
     *
     * @param int $user_id
     * @param Condition\MonthlySummaryCondition $condition
     * @param int $months_ago 見ている月から何か月前と比べるか。1 で前月
     * @return array ['groups' => [小項目 ID => 金額], 'totals' => [income|expense|total => 金額],
     *                'period' => [begin_date|end_date|previous_begin_date|previous_end_date],
     *                'cut_day' => 前月を末日より前で切った日 (丸ごとなら null),
     *                'month' => 比べた月 ('Y-m'。日付範囲で比べたときと空のときは null)]
     *               金額は集計表の小項目合計・収入合計・支出合計・合計と同じ値の
     *               取り方。period は今月側と前月側の期間。呼び出し側で日付を
     *               組み直すと、ここでの月末の丸め方 (3/31 に対する 2/28) と
     *               ずれるため返す。month は見出しに出す月で、同じ理由で返す。
     *               日付範囲のときの見出しは period の日付から作る。
     */
    public function getPreviousMonthSummary($user_id, Condition\MonthlySummaryCondition $condition, $months_ago = 1)
    {
        $empty = ['groups' => [], 'totals' => [], 'period' => [], 'cut_day' => null, 'month' => null];
        $month = null;
        $cut_day = null;

        if ($condition->hasDateRange()) {
            $period = $this->buildRangeComparisonPeriod($condition->getDateRange(), $months_ago);

            if ($period === null) {
                return $empty;
            }

        } else {
            $date_month = $condition->date_month ?: date('Y-m');

            if (!preg_match('/\A\d{4}-\d{2}\z/', $date_month)) {
                return $empty;
            }

            $period = $this->buildComparisonPeriod($date_month, null, $months_ago);
            $month = substr($period['previous_begin_date'], 0, 7);

            // 前月を末日より前で切ったときは、その日を返す。画面の見出しに出さないと、
            // 前月の月別集計と数字が合わずに間違って見える。3/31 に対する 2/28 の
            // ように、切った日が末日と重なるときは丸ごとなので返さない。
            // 日付範囲のときは見出しに期間そのものを出すので要らない。
            if ($period['previous_end_date'] !== date('Y-m-t', strtotime($period['previous_begin_date']))) {
                $cut_day = (int) date('j', strtotime($period['previous_end_date']));
            }
        }

        $summary = $this->getMonthlySummary($user_id, new Condition\MonthlySummaryCondition([
            'begin_date' => $period['previous_begin_date'],
            'end_date' => $period['previous_end_date'],
        ]));

        $groups = [];

        foreach ($summary['category_summary'] as $cost_summary) {
            foreach ($cost_summary as $activity_category_summary) {
                foreach ($activity_category_summary['data'] as $activity_category_item_id => $item_summary) {
                    $groups[$activity_category_item_id] = $item_summary['group_amount'];
                }
            }
        }

        return [
            'groups' => $groups,
            'totals' => [
                'income' => $summary['income_summary']['income_amount'],
                'expense' => $summary['expense_summary']['expense_amount'],
                'total' => $summary['total_amount'],
            ],
            'period' => $period,
            'cut_day' => $cut_day,
            'month' => $month
        ];
    }

    /**
     * 小項目ごとに、見ている月の額が前月から増えたか減ったかを返す。
     *
     * 差は額の大きさで取る。支出は DB 上負なので、値をそのまま引くと
     * 「使った額が増えた」が負になり、収入と向きが逆になる。どちらも
     * 「額が増えた」を正に揃え、画面は上向きの矢印 1 つで表せるようにする。
     * 符号の向きはダッシュボード (getVariableExpenseComparison の
     * difference) と同じ。
     *
     * 増えたことが家計にとって良いかどうかは収入と支出で逆になるので、
     * 大項目の収支の種類も添える。
     *
     * @param array $summary getMonthlySummary() の戻り値 (見ている月)
     * @param array $previous getPreviousMonthSummary() の戻り値 (前月)。空なら比べない
     * @return array [小項目 ID => ['difference' => 額の差 (正なら増えた),
     *                             'balance_type' => ActivityCategory::BALANCE_TYPE_*]]
     */
    public function getMonthOverMonthChanges(array $summary, array $previous)
    {
        $changes = [];

        if (!sizeof($previous['groups'] ?? [])) {
            return $changes;
        }

        foreach ($summary['category_summary'] as $cost_summary) {
            foreach ($cost_summary as $activity_category_summary) {
                foreach ($activity_category_summary['data'] as $activity_category_item_id => $item_summary) {
                    // 前月の側にない小項目 (前月を集計した後に作ったもの) は比べる
                    // 相手がないので出さない。0 円として扱うと、作っただけで
                    // 「増えた」と出る。
                    if (!isset($previous['groups'][$activity_category_item_id])) {
                        continue;
                    }

                    $changes[$activity_category_item_id] = [
                        'difference' => abs($item_summary['group_amount']) - abs($previous['groups'][$activity_category_item_id]),
                        'balance_type' => $item_summary['balance_type'],
                    ];
                }
            }
        }

        return $changes;
    }

    /**
     * 詳細検索の日付範囲を、月単位でずらした期間と比べるための 2 つの期間を
     * 組み立てる。12/1〜12/7 を 1 か月ずらすと 11/1〜11/7。
     *
     * 日数でずらさない (7 日の範囲を 7 日前へ、など)。月の同じ日どうしを
     * 並べるほうが、給与日や引き落とし日のように月の決まった日に起きる
     * 収支が同じ欄に揃う。
     *
     * 末日で終わる範囲は、ずらした先でも末日で終える。11/1〜11/30 を 1 か月
     * ずらして 10/1〜10/30 にすると、31 日の収支が抜ける。ずらした先に
     * 同じ日がない日 (3/30 に対する 2 月) は、その月の末日に寄せる。
     *
     * 次の場合は null を返す (比べない)。
     *  - 開始日か終了日の片方しかない、または開始日が終了日より後
     *  - 1 か月ずらした範囲が元の範囲と重なる (範囲が 1 か月より長い)。
     *    同じ収支が隣り合う 2 つの欄に数えられ、増減が読めなくなる
     *
     * @param stdClass $date_range BaseDateCondition::getDateRange() の戻り値
     * @param int $months_ago 何か月ずらすか
     * @return array|null [begin_date|end_date|previous_begin_date|previous_end_date]
     */
    private function buildRangeComparisonPeriod($date_range, $months_ago)
    {
        $begin_date = $date_range->begin_date;
        $end_date = $date_range->end_date;

        if ($begin_date === null || $end_date === null) {
            return null;
        }

        // getDateRange は '2026-12-1' のような 0 なしの日付もそのまま返す。
        // 文字列で大小を比べるので、ここで形を揃える。
        $begin_date = date('Y-m-d', strtotime($begin_date));
        $end_date = date('Y-m-d', strtotime($end_date));

        if ($begin_date > $end_date) {
            return null;
        }

        if ($this->shiftDateByMonths($end_date, 1) >= $begin_date) {
            return null;
        }

        return [
            'begin_date' => $begin_date,
            'end_date' => $end_date,
            'previous_begin_date' => $this->shiftDateByMonths($begin_date, $months_ago),
            'previous_end_date' => $this->shiftDateByMonths($end_date, $months_ago)
        ];
    }

    /**
     * 日付を $months_ago か月前の同じ日へずらす。
     *
     * 末日は末日へ (11/30 は 10/31)。同じ日がない月では末日に寄せる
     * (3/30 は 2/28)。strtotime の '-1 month' は 3/30 を 3/2 へ繰り越す。
     *
     * @param string $date 'Y-m-d'
     * @param int $months_ago
     * @return string 'Y-m-d'
     */
    private function shiftDateByMonths($date, $months_ago)
    {
        $timestamp = strtotime($date);
        $target_begin = strtotime(date('Y-m-01', $timestamp) . ' -' . (int) $months_ago . ' month');
        $target_last_day = (int) date('t', $target_begin);

        $day = date('j', $timestamp) === date('t', $timestamp)
            ? $target_last_day
            : min((int) date('j', $timestamp), $target_last_day);

        return date('Y-m-', $target_begin) . sprintf('%02d', $day);
    }

    /**
     * 前月と比べる 2 つの期間を組み立てる。
     *
     * 当月は今日までで区切り、前月も同じ日数で切る。月末まで経っていない額を
     * 丸ごと前月と比べると必ず減ったように見えるため。過ぎた月は両方とも
     * 月末まで。
     *
     * @param string $date_month 'YYYY-MM' 形式で、当月かそれ以前であること
     * @param int|null $day 当月をこの日で区切る。省略すると今日。当月の日の
     *                      範囲 (1 から末日) にあること。過ぎた月には効かない
     * @param int $months_ago 比べる相手を何か月前に取るか。previous_* はこの月を指す
     * @return array [begin_date|end_date|previous_begin_date|previous_end_date]
     */
    private function buildComparisonPeriod($date_month, $day = null, $months_ago = 1)
    {
        $begin_date = $date_month . '-01';
        // 月初から引くので、31 日のような月末で月が飛ぶことはない。
        $previous_begin_date = date('Y-m-01', strtotime($begin_date . ' -' . (int) $months_ago . ' month'));

        if ($date_month === date('Y-m')) {
            $day = $day ?? (int) date('j');
            $end_date = $date_month . '-' . sprintf('%02d', $day);

            // 前月に同じ日がない場合 (3/31 に対する 2 月) は前月の末日まで。
            $previous_day = min($day, (int) date('t', strtotime($previous_begin_date)));
            $previous_end_date = date('Y-m-', strtotime($previous_begin_date)) . sprintf('%02d', $previous_day);

        } else {
            $end_date = date('Y-m-t', strtotime($begin_date));
            $previous_end_date = date('Y-m-t', strtotime($previous_begin_date));
        }

        return [
            'begin_date' => $begin_date,
            'end_date' => $end_date,
            'previous_begin_date' => $previous_begin_date,
            'previous_end_date' => $previous_end_date
        ];
    }

    /**
     * 今月の変動支出を小項目ごとに集計し、前月の同じ時点との差額を添える。
     *
     * 収入と固定支出は外す。どちらも月のうち決まった日にまとめて記録される
     * ため、月の途中で前月と比べても、給与日や家賃の登録日を過ぎたかどうかが
     * 出るだけで使いすぎの目安にならない。残高も収入を含む以上は同じ。
     *
     * 差額は率ではなく金額で返す。元が小さい小項目は率が跳ね上がり (100 円から
     * 300 円で +200%)、額の大きい小項目より目立ってしまうため。
     *
     * 今月の記録がない小項目は返さない。棒が描けないうえ、小項目は
     * 利用者が好きなだけ作れるので、使っていない分まで並べると画面が伸びる。
     * 落とした分は合計には含める。
     *
     * 締め日は今日から動かせる。今日まででは、先月のその先の何日かで大きく
     * 使っていたかどうかが見えない (先月は 12 日の 1 日で 3 万円使っており、
     * 11 日まででは今月が下回って見えても、12 日まででは上回っていた)。
     * 先の日まで進めると、日付を先にして登録した予定の支出も入る。
     *
     * @param int $user_id
     * @param int $limit 返す小項目の数。今月の金額が多い順。
     * @param int|null $day 今月をこの日で区切る。省略すると今日。今月の
     *                      1 から末日までであること (呼び出し側で検証する)
     * @return array ['groups' => [['activity_category_item_id', 'item_name', 'amount',
     *                             'previous_amount', 'difference'], ...],
     *                'group_count' => 今月の記録がある小項目の数,
     *                'largest_amount' => 返した小項目の、今月と先月を通した最大額,
     *                'total' => ['amount', 'previous_amount', 'difference'],
     *                'period' => [begin_date|end_date|previous_begin_date|previous_end_date],
     *                'selectable_dates' => ['min' => 'Y-m-d', 'max' => 'Y-m-d']]
     *               金額は支出を正で返す。difference は正なら前月より使っている。
     *               group_count は $limit で切る前の数。棒が全部かどうかを
     *               画面が言えるように返す。
     *               selectable_dates は締め日に選べる範囲で、今月の 1 日から末日。
     */
    public function getVariableExpenseComparison($user_id, $limit, $day = null)
    {
        $period = $this->buildComparisonPeriod(date('Y-m'), $day);

        $current = $this->sumVariableExpenseByGroup($user_id, $period['begin_date'], $period['end_date']);
        $previous = $this->sumVariableExpenseByGroup($user_id, $period['previous_begin_date'], $period['previous_end_date']);

        $groups = [];

        foreach ($current as $activity_category_item_id => $row) {
            $previous_amount = isset($previous[$activity_category_item_id])
                ? $previous[$activity_category_item_id]['amount']
                : 0;

            $groups[] = [
                'activity_category_item_id' => $activity_category_item_id,
                'item_name' => $row['item_name'],
                'amount' => $row['amount'],
                'previous_amount' => $previous_amount,
                'difference' => $row['amount'] - $previous_amount
            ];
        }

        // 今月使った額の多い順。同額のときは小項目の並び順で落ち着かせる
        // (順序が実行ごとに変わると、読む人には理由のない入れ替わりに見える)。
        usort($groups, function($a, $b) {
            return [$b['amount'], $a['activity_category_item_id']] <=> [$a['amount'], $b['activity_category_item_id']];
        });

        $total_amount = array_sum(array_column($current, 'amount'));
        $total_previous_amount = array_sum(array_column($previous, 'amount'));

        $total = [
            'amount' => $total_amount,
            'previous_amount' => $total_previous_amount,
            'difference' => $total_amount - $total_previous_amount
        ];

        $visible_groups = array_slice($groups, 0, $limit);

        return [
            'groups' => $visible_groups,
            'group_count' => sizeof($groups),
            'largest_amount' => $this->largestVariableExpense($visible_groups),
            'total' => $total,
            'period' => $period,
            // 締め日は今月の中だけで選ばせる。前月へまたぐと比べる相手が
            // 前々月になり「今月の変動支出」ではなくなる。末日より先は来月。
            'selectable_dates' => [
                'min' => $period['begin_date'],
                'max' => date('Y-m-t', strtotime($period['begin_date']))
            ]
        ];
    }

    /**
     * 棒の長さを決める基準。並べる小項目の、今月と先月を通した最大額。
     *
     * 先月の分まで見るのは、今月の最大値だけを基準にすると、先月のほうが
     * 多かった小項目で先月の棒が枠からはみ出すため。
     *
     * 基準を画面側で組み立てない。並びが今月の額の降順であることに頼って
     * 先頭を取る書き方になり、並べ方を変えた瞬間に黙って狂う。
     *
     * @param array $groups
     * @return int 0 より大きい。$groups は今月の額が正の小項目だけを持つ
     *             (@see ActivityService::sumVariableExpenseByGroup)
     */
    private function largestVariableExpense(array $groups)
    {
        $amounts = [];

        foreach ($groups as $group) {
            $amounts[] = $group['amount'];
            $amounts[] = $group['previous_amount'];
        }

        return $amounts ? max($amounts) : 0;
    }

    /**
     * 変動支出を小項目ごとに合計する。支出は負で記録されているため
     * 符号を反転し、使った額が多いほど大きくなるようにする。
     *
     * 返金が上回って純額がプラスになった小項目は落とす。棒の長さが負に
     * なり、支出の並びに混ぜると読めないため。
     *
     * @param int $user_id
     * @param string $begin_date
     * @param string $end_date
     * @return array [小項目 ID => ['item_name', 'amount']]
     */
    private function sumVariableExpenseByGroup($user_id, $begin_date, $end_date)
    {
        $rows = DB::table('activities AS a')
            ->select(DB::raw('a.activity_category_item_id, acg.item_name, SUM(a.amount) AS amount'))
            ->join('activity_category_items AS acg', 'a.activity_category_item_id', '=', 'acg.id')
            ->join('activity_categories AS ac', 'acg.activity_category_id', '=', 'ac.id')
            ->where('a.user_id', '=', $user_id)
            ->where('ac.cost_type', '=', Models\ActivityCategory::COST_TYPE_VARIABLE)
            ->where('ac.balance_type', '=', Models\ActivityCategory::BALANCE_TYPE_EXPENSE)
            ->whereBetween('a.activity_date', [$begin_date . ' 00:00:00', $end_date . ' 23:59:59'])
            ->whereNull('a.delete_date')
            ->whereNull('acg.delete_date')
            ->whereNull('ac.delete_date')
            ->groupBy('a.activity_category_item_id')
            ->groupBy('acg.item_name')
            ->get();

        $groups = [];

        foreach ($rows as $row) {
            $amount = -1 * (int) $row->amount;

            if ($amount <= 0) {
                continue;
            }

            $groups[$row->activity_category_item_id] = [
                'item_name' => $row->item_name,
                'amount' => $amount
            ];
        }

        return $groups;
    }

    /**
     * 推移グラフ用に、小項目ごとの金額を期間順に取得する。
     *
     * 横軸の刻みは集計表と揃える (詳細検索の出力形式に従い年単位か月単位)。
     * 系列は小項目。小項目まで割ると系列が増えすぎて線が読めない。
     *
     * 支出は符号を反転して返し、使った額が多いほど線が上に来るようにする
     * (集計表は負のまま表示するので、そこだけ向きが異なる)。abs ではなく
     * 反転なのは、返金が上回って純額がプラスの小項目を下向きに出すため。
     *
     * ある期間に記録のない小項目は 0 ではなく null にする。0 を返すと
     * 「その期間は使っていない」と「記録がない」が区別できないため。
     *
     * @param int $user_id
     * @param Condition\YearlyTrendCondition $condition
     * @return array ['labels' => [...], 'series' => [['name' => 小項目, 'data' => [...]]]]
     */
    public function getYearlyTrend($user_id, Condition\YearlyTrendCondition $condition)
    {
        $empty = ['labels' => [], 'series' => []];

        $begin_year = (int) $condition->begin_year;
        $end_year = (int) $condition->end_year;

        if (!$begin_year || !$end_year || $begin_year > $end_year) {
            return $empty;
        }

        $date_group_format = ($condition->output_type == Condition\YearlySummaryCondition::OUTPUT_TYPE_YEARLY)
            ? '%Y'
            : '%Y/%m';

        $builder = DB::table('activities AS a')
            ->select(DB::raw(
                'DATE_FORMAT(a.activity_date, \'' . $date_group_format . '\') AS date_group,'
                .' ac.id AS activity_category_id,'
                .' ac.category_name,'
                .' ac.sort_order,'
                .' ac.balance_type,'
                .' SUM(a.amount) AS amount'
            ))
            ->join('activity_category_items AS acg', 'a.activity_category_item_id', '=', 'acg.id')
            ->join('activity_categories AS ac', 'acg.activity_category_id', '=', 'ac.id')
            ->where('a.user_id', '=', $user_id)
            ->whereBetween('a.activity_date', [
                sprintf('%04d-01-01 00:00:00', $begin_year),
                sprintf('%04d-12-31 23:59:59', $end_year),
            ])
            ->whereNull('a.delete_date')
            ->whereNull('acg.delete_date')
            ->whereNull('ac.delete_date');

        $this->applyKeyword($builder, $condition->keyword, 'a.');

        if ($condition->balance_type) {
            $builder->where('ac.balance_type', '=', $condition->balance_type);
        }

        // ONLY_FULL_GROUP_BY は列の別名を受け付けないため、実際の列名で指定する。
        $rows = $builder->groupBy('date_group')
            ->groupBy('ac.id')
            ->groupBy('ac.category_name')
            ->groupBy('ac.sort_order')
            ->groupBy('ac.balance_type')
            ->orderBy('date_group', 'asc')
            ->orderBy('ac.sort_order', 'asc')
            ->orderBy('ac.id', 'asc')
            ->get();

        if (!count($rows)) {
            return $empty;
        }

        // 横軸は集計表と同じく、記録のあった期間だけを並べる。
        $labels = [];
        $categories = [];
        $amounts = [];

        foreach ($rows as $row) {
            // 支出は負で記録されている。上向きに描くため向きを揃える。
            $sign = ($row->balance_type == Models\ActivityCategory::BALANCE_TYPE_EXPENSE) ? -1 : 1;

            $labels[$row->date_group] = true;
            $categories[$row->activity_category_id] = $row->category_name;
            $amounts[$row->activity_category_id][$row->date_group] = $sign * (int) $row->amount;
        }

        $labels = array_keys($labels);
        sort($labels);

        $series = [];

        foreach ($categories as $activity_category_id => $category_name) {
            $data = [];

            foreach ($labels as $label) {
                $data[] = $amounts[$activity_category_id][$label] ?? null;
            }

            $series[] = [
                'name' => $category_name,
                'data' => $data,
            ];
        }

        return ['labels' => $labels, 'series' => $series];
    }

    /**
     * 収支が発生している年のリストを取得する。
     *
     * @param int $user_id
     * @return array
     */
    public function getYearlyList($user_id)
    {
        $builder = $this->activity->where('user_id', '=', $user_id)
            ->select(DB::raw('DATE_FORMAT(activity_date, \'%Y\') AS yearly_group'))
            ->groupBy('yearly_group')
            ->orderBy('yearly_group', 'desc');
        $array = $builder->pluck('yearly_group', 'yearly_group')->all();

        return $array;
    }

    /**
     * 年別集計の結果を取得する。
     *
     * @param int $user_id
     * @param Condition\YearlySummaryCondition $condition
     * @return array
     */
    public function getYearlySummary($user_id, Condition\YearlySummaryCondition $condition)
    {
        // 年は利用者入力から来る。%s のままだと 'abc-01-01 00:00:00' のような
        // 日付にならない文字列を組み立ててしまうため、整数に寄せてから埋める。
        $begin_year = (int) $condition->begin_year;
        $end_year = (int) $condition->end_year;

        // 推移グラフ (@see ActivityService::getYearlyTrend) と同じ判定にする。
        // 片方だけ緩いと、同じ検索条件で表とグラフの対象期間がずれる。
        $is_valid_range = $begin_year && $end_year && $begin_year <= $end_year;

        $begin_date = sprintf('%04d-01-01 00:00:00', $begin_year);
        $end_date = sprintf('%04d-12-31 23:59:59', $end_year);

        // 既定も推移グラフと揃える。未指定なら月単位。
        $date_group_format = ($condition->output_type == Condition\YearlySummaryCondition::OUTPUT_TYPE_YEARLY)
            ? '%Y'
            : '%Y/%m';

        $builder = DB::table('activities AS a')
            ->select(DB::raw('DATE_FORMAT(a.activity_date, \'' . $date_group_format . '\') AS date_group, ac.id AS activity_category_id, ac.category_name, ac.cost_type, ac.balance_type, acg.id as activity_category_item_id, SUM(a.amount) AS group_amount'))
            ->join('activity_category_items AS acg', 'a.activity_category_item_id', '=', 'acg.id')
            ->join('activity_categories AS ac', 'acg.activity_category_id', '=', 'ac.id')
            ->where('a.user_id', $user_id)
            ->whereBetween('a.activity_date', [$begin_date, $end_date])
            ->whereNull('a.delete_date')
            ->whereNull('acg.delete_date')
            ->whereNull('ac.delete_date')
            // ONLY_FULL_GROUP_BY 対策。a.activity_category_item_id は内部結合で
            // acg.id と一致するため、以下の列は関数従属し group は分割されない。
            ->groupBy('date_group')
            ->groupBy('a.activity_category_item_id')
            ->groupBy('acg.id')
            ->groupBy('acg.sort_order')
            ->groupBy('ac.id')
            ->groupBy('ac.category_name')
            ->groupBy('ac.cost_type')
            ->groupBy('ac.balance_type')
            ->orderBy('date_group', 'DESC')
            ->orderBy('ac.cost_type', 'ASC')
            ->orderBy('ac.balance_type', 'ASC')
            ->orderBy('acg.sort_order', 'ASC');

        // 推移グラフ (@see ActivityService::getYearlyTrend) と同じ当たり方をさせる。
        $this->applyKeyword($builder, $condition->keyword, 'a.');

        $result = $is_valid_range ? $builder->get() : collect();

        $data = [];
        $footers = [
            'yearly_total_activity_categories' => [],
            'yearly_total_expense_amount' => 0,
            'yearly_total_income_amount' => 0,
            'yearly_total_result_amount' => 0
        ];

        if (count($result)) {
            foreach ($result as $name => $value) {
                if (!isset($data[$value->date_group])) {
                    $data[$value->date_group]['total_expense_amount'] = 0;
                    $data[$value->date_group]['total_income_amount'] = 0;
                    $data[$value->date_group]['total_amount'] = 0;
                }

                if (!isset($data[$value->date_group]['amount'][$value->cost_type][$value->activity_category_id][$value->activity_category_item_id])) {
                    $data[$value->date_group]['amount'][$value->cost_type][$value->activity_category_id][$value->activity_category_item_id] = 0;
                }

                $data[$value->date_group]['amount'][$value->cost_type][$value->activity_category_id][$value->activity_category_item_id] += $value->group_amount;

                if ($value->balance_type == Models\ActivityCategory::BALANCE_TYPE_EXPENSE) {
                    $data[$value->date_group]['total_expense_amount'] += $value->group_amount;
                    $footers['yearly_total_expense_amount'] += $value->group_amount;

                } else {
                    $data[$value->date_group]['total_income_amount'] += $value->group_amount;
                    $footers['yearly_total_income_amount'] += $value->group_amount;
                }

                $data[$value->date_group]['total_amount'] += $value->group_amount;
                $footers['yearly_total_result_amount'] += $value->group_amount;

                if (!isset($footers['yearly_total_activity_categories'][$value->activity_category_item_id])) {
                    $footers['yearly_total_activity_categories'][$value->activity_category_item_id] = 0;
                }

                $footers['yearly_total_activity_categories'][$value->activity_category_item_id] += $value->group_amount;
            }
        }

        $headers = $this->activity_category->getCategoryItemData($user_id);

        // 小項目数を取得
        $header_size = [
            'total' => 0,
            'cost_type' => [
                Models\ActivityCategory::COST_TYPE_VARIABLE => 0,
                Models\ActivityCategory::COST_TYPE_CONSTANT => 0
            ]
        ];

        foreach ($headers as $cost_type => $activity_category_items) {
            foreach ($activity_category_items as $activity_categories) {
                $count = sizeof($activity_categories['activity_category_items']);

                $header_size['total'] += $count;
                $header_size['cost_type'][$cost_type] += $count;
            }
        }

        $summary = [];
        $summary['headers'] = $headers;
        $summary['header_size'] = $header_size;
        $summary['data'] = $data;
        $summary['footers'] = $footers;

        return $summary;
    }

    /**
     * 変動収支履歴を取得する。
     *
     * 発生日が今日より後のものは返さない。家賃や給与を先の日付で登録すると、
     * それが常に一覧の先頭を占め、「最近の」履歴として直近に記録したものが
     * 押し出されていた。今月の変動支出 (@see ActivityService::buildComparisonPeriod)
     * も今日までで区切っており、ダッシュボードの 2 つで基準が食い違わないようにする。
     *
     * 同じ日の中では後から登録したものを先に出す。発生日だけで並べても、
     * 今は activity_date の索引を逆にたどるため結果的に id の降順になるが、
     * それは実行計画の都合で、索引を足せば変わりうる。そうなると枠の境目に
     * ある行が表示のたびに入れ替わり、今記録したものが同じ日の古い行に
     * 押し出される。
     *
     * @param int $user_id
     * @param int $limit
     * @return Collection
     */
    public function getHistories($user_id, $limit)
    {
        $builder = $this->activity->where('user_id', '=', $user_id)
            ->where('activity_date', '<=', date('Y-m-d'))
            ->orderBy('activity_date', 'desc')
            ->orderBy('id', 'desc')
            ->limit($limit);

        return $builder->get();
    }

    /**
     * 場所別の収支ランキングを取得する。
     *
     * @param int $user_id
     * @param RankingCondition $condition
     * @return Collection
     */
    public function getRankingByLocation($user_id, $condition)
    {
        $builder = DB::table('activities AS a')
            // 場所ごとの集計だが item_name は場所に関数従属しない (同じ場所を
            // 複数の小項目で使える)。従来はどれか 1 件が任意に選ばれていたので、
            // MIN で明示的に 1 件へ畳む (MariaDB に ANY_VALUE はない)。
            ->select(DB::raw('MIN(acg.item_name) AS item_name, a.location, COUNT(a.location) AS count, SUM(a.amount) AS amount'))
            ->join('activity_category_items AS acg', 'a.activity_category_item_id', '=', 'acg.id')
            ->where('a.user_id', '=', $user_id)
            ->where('a.location', '!=', '');

        $date_range = $condition->getDateRange();

        if (strlen($date_range->begin_date)) {
            if (strlen($date_range->end_date)) {
                $builder->whereBetween('a.activity_date', [$date_range->begin_date, $date_range->end_date]);
            } else {
                $builder->where('a.activity_date', '>=', $date_range->begin_date);
            }

        } else if (strlen($date_range->end_date)) {
            $builder->where('a.activity_date', '<=', $date_range->end_date);
        }

        $builder->whereNull('a.delete_date')
            ->whereNull('acg.delete_date')
            ->groupBy('a.location')
            ->orderBy('count', 'desc')
            // 回数が同じ場所の順を決める。決めないと開くたびに入れ替わり、
            // 上限で切れる境目では出る場所そのものが変わる。
            ->orderBy('a.location', 'asc')
            ->limit($condition->limit);

        return $builder->get();
    }


    /**
     * 利用額別の支出ランキングを取得する。
     *
     * @param int $user_id
     * @param RankingCondition $condition
     * @return Collection
     */
    public function getRankingByExpense($user_id, $condition)
    {
        $builder = $this->activity->where('user_id', '=', $user_id)
            ->whereHas('activityCategoryItem', function($builder) {
                $builder->whereHas('activityCategory', function($builder) {
                    $builder->where('cost_type', '=', Models\ActivityCategory::COST_TYPE_VARIABLE);
                    $builder->where('balance_type', '=', Models\ActivityCategory::BALANCE_TYPE_EXPENSE);
                });
            })
            ->activityDate($condition->getDateRange())
            ->orderBy('amount', 'asc')
            // @see getRankingByLocation。同額の順を決める。
            ->orderBy('id', 'asc')
            ->limit($condition->limit);

        return $builder->get();
    }
}
