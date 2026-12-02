<?php
namespace App\Models;

use Lang;
use Validator;

class Activity extends BaseModel {
    const CREDIT_FLAG_USE = 1;
    const CREDIT_FLAG_UNUSE = 0;
    const SPECIAL_FLAG_USE = 1;
    const SPECIAL_FLAG_UNUSE = 0;

    protected $guarded = ['id'];
    protected $rules = [
        'activity_date' => 'required|date',
        'activity_category_item_id' => 'required',
        'location' => 'max:64',
        'content' => 'max:255',
        // numeric だけだと '1.5' や '1e5' を通してしまう。前者は int カラムへの
        // 保存時に丸められ、後者は 100000 として解釈されるため、入力した額と
        // 保存される額が食い違う。範囲は amount カラム (int) の上下限。
        'amount' => 'required|integer|between:-2147483648,2147483647'
    ];

    public function user()
    {
        return $this->belongTo('App\Models\User');
    }

    public function activityCategoryItem()
    {
        return $this->belongsTo('App\Models\ActivityCategoryItem');
    }

    /**
     * @param Illuminate\Database\Eloquent\Builder $builder
     * @param stdClass $date_range
     */
    public function scopeActivityDate($builder, $date_range)
    {
        if (strlen($date_range->begin_date)) {
            if (strlen($date_range->end_date)) {
                $builder->whereBetween('activity_date', [$date_range->begin_date, $date_range->end_date]);
            } else {
                $builder->where('activity_date', '>=', $date_range->begin_date);
            }

        } else if (strlen($date_range->end_date)) {
            $builder->where('activity_date', '<=', $date_range->end_date);
        }
    }

    /**
     * @param array $fields
     * @param array &$valid_fields
     * @return bool
     */
    public function validateVariableFields(array $fields, array &$valid_fields = [])
    {
        $has_error = false;
        $result = false;
        $j = sizeof($fields['activity_date']);
        $k = 0;

        for ($i = 0; $i < $j; $i++) {
            // 日付が入力されている場合は検証対象
            if (strlen($fields['activity_date'][$i])) {
                $rules = [
                    sprintf('activity_date.%s', $i) => $this->rules['activity_date'],
                    sprintf('activity_category_item_id.%s', $i) => $this->rules['activity_category_item_id'],
                    sprintf('location.%s', $i) => $this->rules['location'],
                    sprintf('content.%s', $i) => $this->rules['content'],
                    sprintf('amount.%s', $i) => $this->rules['amount']
                ];

                $attribute_names = [
                    sprintf('activity_date.%s', $i) => Lang::get('validation.attributes.activity_date'),
                    sprintf('activity_category_item_id.%s', $i) => Lang::get('validation.attributes.item_name'),
                    sprintf('location.%s', $i) => Lang::get('validation.attributes.location'),
                    sprintf('content.%s', $i) => Lang::get('validation.attributes.content'),
                    sprintf('amount.%s', $i) => Lang::get('validation.attributes.amount')
                ];

                $validator = Validator::make($fields, $rules);
                $validator->setAttributeNames($attribute_names);

                if ($validator->fails()) {
                    $has_error = true;
                    $this->errors = $validator->messages();

                    break;
                }

                $valid_fields[$k]['activity_date'] = $fields['activity_date'][$i];
                $valid_fields[$k]['activity_category_item_id'] = $fields['activity_category_item_id'][$i];
                $valid_fields[$k]['amount'] = $fields['amount'][$i];
                // location と content は任意項目で未送信になりうる。
                $valid_fields[$k]['location'] = $fields['location'][$i] ?? null;
                $valid_fields[$k]['content'] = $fields['content'][$i] ?? null;

                if (isset($fields['credit_flag'][$i])) {
                    $valid_fields[$k]['credit_flag'] = $fields['credit_flag'][$i];
                } else {
                    $valid_fields[$k]['credit_flag'] = Activity::CREDIT_FLAG_UNUSE;
                }

                // 特別収支は画面から外した。カラムは残っているので既定値を入れる。
                $valid_fields[$k]['special_flag'] = Activity::SPECIAL_FLAG_UNUSE;

                $k++;
            }
        }

        if (sizeof($valid_fields) == 0 && !$has_error) {
            $validator = Validator::make([], []);
            $validator->messages()->add('none', Lang::get('validation.custom.create_record_none'));
            $this->errors = $validator->messages();

        } else if (!$has_error) {
            $result = true;
        }

        return $result;
    }

    /**
     * 固定収支の入力を検証する。
     *
     * 入力は activity_date[月][小項目 ID] の形で届く。月も小項目 ID も
     * 利用者が決められるキーなので、値と同じく信用しない。
     *
     * 規則は取り出した値そのものへ当てる。以前は 'amount.{月}.{ID}' という
     * パスを規則に渡し、保存する値は $fields['amount'][月][ID] から読んで
     * いた。Validator はパスを '.' で階層に割るため、月を '2024.05' にして
     * amount[2024][05][ID] におとりを置くと、検証されるのはおとりで、
     * 保存されるのは検証されていない amount[2024.05][ID] になった。
     * '1e5' や桁あふれがそのまま保存へ進んでいた。
     *
     * 発生日が対象の月に入っていることも見る。12 月の画面で 11 月の日付を
     * 入れると 11 月の行として保存され、11 月の固定収支が 2 行になる。
     * 入力画面は 1 つの小項目に 1 行しか出せないので、片方は編集できず、
     * 月別集計の合計とも合わなくなる。
     *
     * @param array $fields
     * @param array &$valid_fields
     */
    public function validateConstantFields(array $fields, array &$valid_fields = [])
    {
        $result = false;
        $has_error = false;
        $j = 0;

        // 未送信や文字列でも落ちないよう、形が違えば「対象なし」に倒す。
        $activity_dates = $fields['activity_date'] ?? null;
        $target_month = is_array($activity_dates) ? (string) key($activity_dates) : '';
        $rows = [];

        if (preg_match('/\A[0-9]{4}-[0-9]{2}\z/', $target_month) && is_array($activity_dates[$target_month])) {
            $rows = $activity_dates[$target_month];
        }

        foreach ($rows as $activity_category_item_id => $activity_date) {
            // 日付が入力されている場合は検証対象
            if (is_string($activity_date) && strlen($activity_date)) {
                $values = [
                    'activity_date' => $activity_date,
                    'amount' => $fields['amount'][$target_month][$activity_category_item_id] ?? null,
                    // content は任意項目で未送信になりうる。
                    'content' => $fields['content'][$target_month][$activity_category_item_id] ?? null
                ];

                // 変動収支と同じ規則を使う。個別に書くと一方だけ直したときにずれる。
                $validator = Validator::make($values, [
                    'activity_date' => $this->rules['activity_date'],
                    'amount' => $this->rules['amount'],
                    'content' => $this->rules['content']
                ]);

                $validator->after(function($validator) use ($activity_date, $target_month) {
                    $time = strtotime($activity_date);

                    if ($time !== false && date('Y-m', $time) !== $target_month) {
                        $validator->errors()->add(
                            'activity_date',
                            Lang::get('validation.custom.constant_cost.out_of_month', ['month' => str_replace('-', '/', $target_month)])
                        );
                    }
                });

                if ($validator->fails()) {
                    $has_error = true;
                    $this->errors = $validator->messages();

                    break;
                }

                $valid_fields[$j]['activity_category_item_id'] = $activity_category_item_id;
                $valid_fields[$j]['activity_date'] = $values['activity_date'];
                $valid_fields[$j]['amount'] = $values['amount'];
                $valid_fields[$j]['content'] = $values['content'];

                if (isset($fields['credit_flag'][$target_month][$activity_category_item_id])) {
                    $valid_fields[$j]['credit_flag'] = $fields['credit_flag'][$target_month][$activity_category_item_id];
                } else {
                    $valid_fields[$j]['credit_flag'] = Activity::CREDIT_FLAG_UNUSE;
                }

                $j++;
            }
        }

        if (sizeof($valid_fields) == 0 && !$has_error) {
            $validator = Validator::make([], []);
            $validator->messages()->add('none', Lang::get('validation.custom.create_record_none'));
            $this->errors = $validator->messages();

        } else if (!$has_error) {
            $result = true;
        }

        return $result;
    }
}
