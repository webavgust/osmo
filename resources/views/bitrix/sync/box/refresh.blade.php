@extends('components.box.box-static-large')

@section('body')
    <form method="POST" id="generate" >
        <div class="row">
            <div class="col-12 d-flex justify-content-start align-items-start">
                <span class="fs-6">
                    <x-ui.icon.regular icon="fa-circle-1"/>
                </span>
                <div class="fs-6 ms-3 flex-grow-1">
                    Перейдите по адресу
                    <input type="text" class="form-control text-dark-danger" value="https://b29439504.bi.bitrix24.ru/sqllab">
                </div>
            </div>

            <div class="col-12 d-flex justify-content-start align-items-start mt-4">
                <span class="fs-6">
                    <x-ui.icon.regular icon="fa-circle-2"/>
                </span>
                <div class="fs-6 ms-3 flex-grow-1">
                    Выполните запрос
                    <textarea class="form-control" rows="6">{!! $query !!}</textarea>
                </div>
            </div>

            <div class="col-12 d-flex justify-content-start align-items-start mt-4">
                <span class="fs-6">
                    <x-ui.icon.regular icon="fa-circle-3"/>
                </span>
                <div class="fs-6 ms-3 flex-grow-1">
                    Скопируйте результат в буфер и вставьте ниже
                    <textarea class="form-control" id="data"></textarea>
                    <div class="text-danger mt-2" id="sync_error" style="display: none; white-space: pre-wrap;"></div>
                </div>
            </div>

        </div>
    </form>

    <script>
        // идёт запись: кнопка заблокирована, в ней секунды ожидания
        var sync_timer = null;

        function recalc() {
            if(sync_timer) return false;

            data = $("textarea#data").val();
            if(data) {
                $("#btn_save").removeAttr("disabled");
                return true;
            } else {
                $("#btn_save").attr("disabled", 1);
                return false;
            }
        }

        function sync_start() {
            var started = Date.now();
            var label = $("#btn_save span");

            label.text("Синхронизация… 0 с");
            $("#btn_save").attr("disabled", 1);
            $("textarea#data").attr("readonly", 1);
            $("#sync_error").hide();
            sync_timer = setInterval(function () {
                label.text("Синхронизация… " + Math.floor((Date.now() - started) / 1000) + " с");
            }, 1000);
            $("body").block(block_default);
        }

        function sync_stop() {
            clearInterval(sync_timer);
            sync_timer = null;
            $("#btn_save span").text("Синхронизировать");
            $("textarea#data").removeAttr("readonly");
            $("body").unblock();
            recalc();
        }

        // вставленное остаётся в поле, текст ошибки — под ним
        function sync_fail(text) {
            $("#sync_error").text(text).show();
            toastr.error("Синхронизация не завершилась, подробности — в окне", "Это провал!", {
                progressBar: true,
                "timeOut": 3000,
            });
        }

        function save() {
            if(!recalc() || !confirm("Вы действительно хотите удалить текущие данные и внести новые?")) return;

            sync_send(0);
        }

        function sync_send(confirmed) {
            sync_start();

            $.ajax({
                url: "{{ route('api.bitrix.sync.refresh', [$table, '_token' => _token() ]) }}",
                type: "POST",
                dataType: "json",
                data: {
                    data: $("textarea#data").val(),
                    confirmed: confirmed
                },
                success: function (response) {
                    sync_stop();

                    if (response.result == 'success') {
                        box_close();
                        toastr.success(response.answer, "Это успех!");
                        tr = $("tr[table='{{ $table }}']");
                        tr.find(".count").html(response.count);
                        tr.find(".date").html(response.date);
                    } else if (response.result == 'confirm') {
                        if (confirm(response.answer + "\n\nВсё равно заменить данные?")) sync_send(1);
                    } else if (response.error == 'auth') {
                        sync_fail("Вы вышли из портала. Войдите в соседней вкладке и обновите эту страницу.");
                    } else {
                        sync_fail(response.answer || "Не получилось сохранить данные");
                    }
                },
                error: function (xhr) {
                    sync_stop();

                    if (xhr.status == 403) {
                        sync_fail("Нет права на синхронизацию с Битрикс24");
                    } else if (xhr.status == 413) {
                        sync_fail("Вставленный текст слишком большой для сервера");
                    } else if (xhr.status) {
                        sync_fail("Ошибка сервера (" + xhr.status + "). Обновите страницу и посмотрите дату обновления: если она прежняя, данные не изменились");
                    } else {
                        sync_fail("Связь прервалась, ответа нет. Обновите страницу и посмотрите дату обновления: запись могла успеть пройти");
                    }
                }
            });
        }

        $(document).ready(function() {
            $("textarea#data").on("keyup change", function() {
                recalc();
            });
        });
    </script>
@endsection

@section('footer')
    <div class="d-flex justify-content-between align-items-center w-100">
        <x-ui.button.default btn_type="danger" onclick="javascript:box_close();">
            <x-ui.icon.solid icon="fa-close"></x-ui.icon.solid>
            <span>Закрыть</span>
        </x-ui.button.default>

        <x-ui.button.default id="btn_save" btn_type="success" onclick="javascript:save();" disabled>
            <x-ui.icon.solid icon="fa-save"></x-ui.icon.solid>
            <span>Синхронизировать</span>
        </x-ui.button.default>
    </div>
@endsection
