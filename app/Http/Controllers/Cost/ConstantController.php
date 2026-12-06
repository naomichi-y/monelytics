<?php
namespace App\Http\Controllers\Cost;

use Auth;
use Request;
use Lang;
use Redirect;
use View;

use App\Services;

class ConstantController extends \App\Http\Controllers\Controller {
    private $activity;

    /**
     * @see BaseController::__construct()
     */
    public function __construct(Services\UserService $user, Services\ActivityService $activity)
    {
        parent::__construct();

        $this->activity = $activity;
    }

    /**
     * 固定収支を入力する。
     */
    public function create()
    {
        $user_id = Auth::id();
        // 配列も送れる。そのまま渡すと getConstantCosts の strtotime が
        // TypeError になり、この画面が開けなくなる。
        $target_month = Request::input('date_month');

        if (is_array($target_month)) {
            $target_month = null;
        }

        $data = [];
        $data['date_months'] = $this->activity->getConstantCostMonthlyList($user_id);

        if ($target_month === null) {
            $target_month = date('Y-m');
        }

        $data['constant_costs'] = $this->activity->getConstantCosts($user_id, $target_month);
        $data['selected_date_month'] = $target_month;

        // 前月・翌月のボタンが指す先。月別集計と同じく、セレクトの選択肢の
        // 中だけを動く。こちらの選択肢は記録のない月も含めて途切れずに並ぶ
        // (@see ActivityService::getConstantCostMonthlyList) ので、暦の上での
        // 隣へ 1 か月ずつ進み、選択肢の両端で押せなくなる。
        $data['adjacent_months'] = $this->activity->getAdjacentMonths($data['date_months'], $target_month);

        return View::make('cost/constant/create', $data);
    }

    /**
     * 固定収支を登録・更新する
     */
    public function store()
    {
        $fields = Request::only(
            'activity_date',
            'amount',
            'content',
            'credit_flag'
        );
        $errors = [];

        if (!$this->activity->createOrUpdateConstantCosts(Auth::id(), $fields, $errors)) {
            return Redirect::to('cost/constant/create')
                ->withErrors($errors)
                ->withInput();
        }

        return Redirect::back()
            ->with('success', Lang::get('validation.custom.update_success'));
    }

    /**
     * 固定収支レコードを削除する。
     */
    public function destroy($id)
    {
        $this->activity->delete(Auth::id(), $id);

        return Redirect::back()
            ->with('success', Lang::get('validation.custom.delete_success'));
    }
}
