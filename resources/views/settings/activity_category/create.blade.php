<script>
    $(function() {
        // @see settings/activity_category_item/create.blade.php
        var $modal = $("#create-modal");

        var doSubmit = function doSubmit() {
            // 変動・固定の値取得
            var costType = "";

            if ($modal.find("#cost_type_variable").prop("checked")) {
                costType = $modal.find("#cost_type_variable").val();
            } else if ($modal.find("#cost_type_constant").prop("checked")) {
                costType = $modal.find("#cost_type_constant").val();
            }

            // 収支タイプの値取得
            var balanceType = "";

            if ($modal.find("#balance_type_expense").prop("checked")) {
                balanceType = $modal.find("#balance_type_expense").val();
            } else if ($modal.find("#balance_type_income").prop("checked")) {
                balanceType = $modal.find("#balance_type_income").val();
            }

            $.post("/settings/activityCategory",
                {
                    category_name: $modal.find("#category_name").val(),
                    content: $modal.find("#content").val(),
                    cost_type: costType,
                    balance_type: balanceType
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
                    <h4 class="modal-title">大項目の登録</h4>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="閉じる"></button>
                </div>

                <div class="modal-body">
                    <div class="alert alert-dismissible alert-warning d-none" id="ajax-errors">
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="閉じる"></button>
                        <ul class="mb-0" id="ajax-message-list"></ul>
                    </div>

                    <div class="row">
                        <div class="row mb-3">
                            {!! Form::label('category_name', '大項目名', ['class' => 'col-md-3 col-form-label']) !!}
                            <div class="col-md-6">
                                {!! Form::text('category_name', Html::requestValue('category_name'), ['class' => 'form-control']) !!}
                            </div>
                        </div>

                        <div class="row mb-3">
                            {!! Form::label('content', '用途', ['class' => 'col-md-3 col-form-label']) !!}
                            <div class="col-md-6">
                                {!! Form::textarea('content', Html::requestValue('content'), ['class' => 'form-control']) !!}
                            </div>
                        </div>

                        <div class="row mb-3">
                            {!! Form::label('', '変動・固定', ['class' => 'col-md-3 col-form-label']) !!}
                            <div class="col-md-6">
                                <div class="form-check form-check-inline">
                                    {!! Form::radio('cost_type', App\Models\ActivityCategory::COST_TYPE_VARIABLE, false, ['id' => 'cost_type_variable', 'class' => 'form-check-input']) !!}
                                    {!! Form::label('cost_type_variable', '変動収支', ['class' => 'form-check-label']) !!}
                                </div>
                                <div class="form-check form-check-inline">
                                    {!! Form::radio('cost_type', App\Models\ActivityCategory::COST_TYPE_CONSTANT, false, ['id' => 'cost_type_constant', 'class' => 'form-check-input']) !!}
                                    {!! Form::label('cost_type_constant', '固定収支', ['class' => 'form-check-label']) !!}
                                </div>
                            </div>
                        </div>

                        <div class="row mb-3">
                            {!! Form::label('', '収支タイプ', ['class' => 'col-md-3 col-form-label']) !!}
                            <div class="col-md-6">
                                <div class="form-check form-check-inline">
                                    {!! Form::radio('balance_type', App\Models\ActivityCategory::BALANCE_TYPE_INCOME, false, ['id' => 'balance_type_income', 'class' => 'form-check-input']) !!}
                                    {!! Form::label('balance_type_income', '収入', ['class' => 'form-check-label']) !!}
                                </div>
                                <div class="form-check form-check-inline">
                                    {!! Form::radio('balance_type', App\Models\ActivityCategory::BALANCE_TYPE_EXPENSE, false, ['id' => 'balance_type_expense', 'class' => 'form-check-input']) !!}
                                    {!! Form::label('balance_type_expense', '支出', ['class' => 'form-check-label']) !!}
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
