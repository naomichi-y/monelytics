<script>
    $(function() {
        /*
         * セレクタも束ねる先も、このモーダルの中へ閉じる。モーダルは閉じると
         * 取り除かれ、開くたびにこのスクリプトごと取り直す。document に束ねて
         * いたころは開いた回数だけハンドラが残り、開き直して「登録」を 1 回
         * 押すと POST が 2 本出て、同じ項目が 2 件できていた。登録と編集は
         * 欄の id も同じなので、登録を一度開いたあとの編集で Enter を押すと、
         * 編集中の値で新規登録まで走った。
         */
        var $modal = $("#create-modal");

        var doSubmit = function doSubmit() {
            // クレジットカードの値取得
            var creditFlag = $modal.find("#credit_flag_use").prop("checked") ? 1 : 0;

            $.post("/settings/activityCategoryItem",
                {
                    activity_category_id: $modal.find("#activity_category_id").val(),
                    item_name: $modal.find("#item_name").val(),
                    content: $modal.find("#content").val(),
                    credit_flag: creditFlag
                },
                function(data) {
                    if (data["result"] == false) {
                        $modal.find("#ajax-errors").removeClass("d-none");
                        $modal.find("#ajax-message-list > li").remove();

                        $.each(data["errors"], function(key, value) {
                            $modal.find("#ajax-message-list").append("<li>" + value + "</li>");
                        });

                    } else {
                        location.reload();
                    }
                },
                "json"
            );
        }

        $.enterCallback($modal, doSubmit);

        $modal.find("#create").on("click", function() {
            doSubmit();
        });
    });
</script>

<div id="create-modal" class="modal fade" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            {!! Form::open() !!}
                <div class="modal-header">
                    <h4 class="modal-title">小項目の登録</h4>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="閉じる"></button>
                </div>

                <div class="modal-body">
                    <div class="alert alert-dismissible alert-warning d-none" id="ajax-errors">
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="閉じる"></button>
                        <ul class="mb-0" id="ajax-message-list"></ul>
                    </div>

                    <div class="row">
                        <div class="row mb-3">
                            {!! Form::label('activity_category_id', '大項目', ['class' => 'col-md-3 col-form-label']) !!}
                            <div class="col-md-4">
                                {!! Form::select('activity_category_id', $category_list, Html::requestValue('activity_category_id'), ['class' => 'form-select']) !!}
                            </div>
                        </div>

                        <div class="row mb-3">
                            {!! Form::label('item_name', '小項目名', ['class' => 'col-md-3 col-form-label']) !!}
                            <div class="col-md-6">
                                {!! Form::text('item_name', Html::requestValue('item_name'), ['class' => 'form-control']) !!}
                            </div>
                        </div>

                        <div class="row mb-3">
                            {!! Form::label('content', '用途', ['class' => 'col-md-3 col-form-label']) !!}
                            <div class="col-md-6">
                                {!! Form::textarea('content', Html::requestValue('content'), ['class' => 'form-control']) !!}
                            </div>
                        </div>

                        <div class="row mb-3">
                            <label class="col-md-3 col-form-label">
                                <span class="bi bi-credit-card"></span>
                            </label>
                            <div class="col-md-6">
                                <div class="form-check form-check-inline">
                                    {!! Form::checkbox('credit_flag', App\Models\Activity::CREDIT_FLAG_USE, false, ['id' => 'credit_flag_use', 'class' => 'form-check-input']) !!}
                                    {!! Form::label('credit_flag_use', '使用', ['class' => 'form-check-label']) !!}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    {!! Form::button('登録', ['class' => 'btn btn-primary', 'id' => 'create']) !!}
                    {!! Form::button('キャンセル', ['class' => 'btn btn-secondary', 'data-bs-dismiss' => 'modal', 'aria-hidden' => 'true']) !!}
                </div>
            {!! Form::close() !!}
        </div>
    </div>
</div>
