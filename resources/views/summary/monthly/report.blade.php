<script>
    $(function() {
        // テーブルのヘッダのスクロールを固定する。幅の追従も含めて
        // fixTableHeader が面倒を見る (@see assets/js/common.js)。
        $('#tab-container').fixTableHeader({
            table: '#table-selector',
            widthAdjust: 4,
            fixRows: 1
        });
    });
</script>

{{-- 金額は古い月から順に、3 か月前・前々月・前月・見ている月の 4 列で並べる。

     見ている月を現金とクレジットに分けた 2 列はやめた。分けた額は日別集計の
     クレジットの絞り込みで見られる。この表で見比べたいのは月ごとの動きで、
     分けた列が 2 つあると、隣の月と並べたときにどの列を比べればよいのかが
     読みにくい。合算した額は以前の「小項目合計」と同じ値なので、その列を
     見ている月の列として残してある。

     日付範囲で絞っている間は、その範囲を月単位でずらした期間を並べ、
     見出しには期間を書く (12/1〜12/7 の左に 9/1〜9/7、10/1〜10/7、11/1〜11/7)。

     「未指定」や 1 か月より長い範囲では比べる期間を決められない
     (getPreviousMonthSummary が空を返す)。見出しを書けない空の列を
     残さず、比べる 3 列ごと出さない (@see MonthlyController::report)。 --}}
<?php
    $amount_columns = sizeof($comparisons) + 1;

    // 当月を見ているときは、比べる月も今日と同じ日で切っている
    // (getPreviousMonthSummary)。書かないと、その月の月別集計と数字が合わず
    // 間違って見える。
    //
    // 以前は見出しの 1 つずつに「6日まで」と添えていたが、3 列続けて同じ
    // 文言が並び、表の頭がうるさかった。表の下に 1 度だけ、切った期間を
    // 日付で書く (9/1〜9/6・10/1〜10/6)。「9月・10月は6日まで」と文で
    // 書くより、日別集計で開き直すときの範囲がそのまま読める。切った日は
    // 月によって違うことがある (今日が 30 日なら 1 月は 1/1〜1/30) ので、
    // 欄ごとの実際の期間を出す。丸ごとの月は書かない。
    $cut_day_note = implode('・', array_map(
        fn($comparison) => Html::shortDateRange($comparison['period']['previous_begin_date'], $comparison['period']['previous_end_date']),
        array_values(array_filter($comparisons, fn($comparison) => $comparison['cut_day']))
    ));
?>
@if ($summary['cost_size'][App\Models\ActivityCategory::COST_TYPE_VARIABLE] || $summary['cost_size'][App\Models\ActivityCategory::COST_TYPE_CONSTANT])
    <div id="tab-container">
        <table class="table table-hover table-bordered table-highlight" id="table-selector">
            {{-- 金額の 4 列は、今月の欄の増減の矢印と 7 桁 (-1,234,567 円) が
                 md の幅でも並んで収まる 16% ずつ。残りを名前の列で分ける。 --}}
            <colgroup style="width: 10%"></colgroup>
            <colgroup style="width: 11%"></colgroup>
            <colgroup style="width: 15%"></colgroup>
            <colgroup span="{{$amount_columns}}" style="width: 16%"></colgroup>
            <thead>
                <tr>
                    <th class="text-center">収支タイプ</th>
                    <th class="text-center">大項目</th>
                    <th class="text-center">小項目</th>
                    {{-- 今日で切った日は表の下にまとめて書く ($cut_day_note)。 --}}
                    @foreach ($comparisons as $comparison)
                        <th class="text-center">{{Html::monthLabel($comparison['month']) ?? Html::shortDateRange($comparison['period']['previous_begin_date'], $comparison['period']['previous_end_date'])}}</th>
                    @endforeach
                    <th class="text-center">{{Html::monthLabel($current_month) ?? ($current_range ? Html::shortDateRange($current_range->begin_date, $current_range->end_date) : '期間合計')}}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($summary['category_summary'] as $cost_type => $cost_summary)
                    <tr>
                        {{-- 小項目が 1 つも無い側は下の「-」の 1 行だけを出す。件数の 0 を
                             そのまま rowspan に入れると、HTML では「行グループの
                             終わりまで」の意味になり、変動収支が空のときに見出しが
                             固定収支の行まで伸びて、その行の列が 1 つずつ右へずれる。 --}}
                        <th rowspan="{{max(1, $summary['cost_size'][$cost_type])}}">
                            @if ($cost_type == App\Models\ActivityCategory::COST_TYPE_VARIABLE)
                                変動収支
                            @else
                                固定収支
                            @endif
                        </th>
                        <?php $i = 0; ?>
                        @if (sizeof($cost_summary))
                            @foreach ($cost_summary as $activity_category_id => $activity_category_summary)
                                @if ($i > 0)
                                    <tr>
                                @endif
                                <th rowspan="{{sizeof($activity_category_summary['data'])}}">{{{$activity_category_summary['category_name']}}}</th>

                                <?php $j = 0; ?>
                                @foreach ($activity_category_summary['data'] as $activity_category_item_id => $activity_category_item_summary)
                                    @if ($j > 0)
                                        <tr>
                                    @endif
                                        <th>{{{$activity_category_item_summary['item_name']}}}</th>
                                        {{-- 他の金額欄と同じく、その額を作った収支の一覧へ飛べるように
                                             する。期間はその月の側の実日付で渡す。 --}}
                                        @foreach ($comparisons as $comparison)
                                            <td class="text-end">
                                                @if (isset($comparison['groups'][$activity_category_item_id]))
                                                    {!! Html::amountLink($comparison['groups'][$activity_category_item_id], fn($text) => Html::linkWithQueryString('/summary/daily', ['begin_date' => $comparison['period']['previous_begin_date'], 'end_date' => $comparison['period']['previous_end_date'], 'activity_category_item_id[]' => $activity_category_item_id], $text)) !!}
                                                @endif
                                            </td>
                                        @endforeach
                                        {{-- 前月からの増減の矢印は左端に寄せる。金額の後ろに置くと、
                                             矢印のない行と数字の右端が揃わない。 --}}
                                        <td class="text-end">{!! Html::changeIcon($changes[$activity_category_item_id] ?? null) !!}{!! Html::amountLink($activity_category_item_summary['group_amount'], fn($text) => Html::linkWithQueryString($base_link, ['activity_category_item_id[]' => $activity_category_item_id], $text)) !!}</td>
                                    </tr>
                                    <?php $j++; ?>
                                @endforeach
                                <?php $i++; ?>
                            @endforeach
                        @else
                            {{-- 大項目と小項目、金額の列の数だけ。 --}}
                            @for ($k = 0; $k < 2 + $amount_columns; $k++)
                                <th class="text-center">-</th>
                            @endfor
                            </tr>
                        @endif
                @endforeach
            </tbody>
            <tfoot>
                @foreach ([
                    ['label' => '収入合計', 'key' => 'income', 'amount' => $summary['income_summary']['income_amount']],
                    ['label' => '支出合計', 'key' => 'expense', 'amount' => $summary['expense_summary']['expense_amount']],
                    ['label' => '合計', 'key' => 'total', 'amount' => $summary['total_amount']],
                ] as $total)
                    <tr>
                        <th colspan="3">{{$total['label']}}</th>
                        @foreach ($comparisons as $comparison)
                            <td class="text-end">
                                @if (isset($comparison['totals'][$total['key']]))
                                    {!! Html::amount($comparison['totals'][$total['key']]) !!}
                                @endif
                            </td>
                        @endforeach
                        <td class="text-end">{!! Html::amount($total['amount']) !!}</td>
                    </tr>
                @endforeach
            </tfoot>
        </table>
    </div>
    {{-- 表の外に置く。#tab-container の中は fixTableHeader が表を複製して
         重ねるため、中に置くと複製の下に隠れる。 --}}
    @if ($cut_day_note)
        <p class="note cut-day-note">{{$cut_day_note}} の額です。今日までの今月と比べるため、日を揃えています。</p>
    @endif
@else
    <p>データがありません。</p>
@endif
