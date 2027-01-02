<!doctype html>
<html lang="ru"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>ChatGPT · Watch Apps</title>
<style nonce="{{ $nonce }}">
*{box-sizing:border-box}body{margin:0;background:#0e1116;color:#edf0f7;font:16px/1.5 system-ui;display:grid;place-items:center;min-height:100svh}
main{width:min(510px,94vw);padding:clamp(20px,5vw,36px);background:#191e26;border:1px solid #343a44;border-radius:22px}
[hidden]{display:none!important}details{margin-top:12px}summary{cursor:pointer}small a{padding:0;background:none;text-decoration:underline}button:disabled{opacity:.6}
header{color:#afff79;font-weight:650}h1{font-size:26px;line-height:1.2}p,small{color:#bec6d2;overflow-wrap:anywhere}
button,a{color:inherit;background:#313948;border:none;border-radius:12px;padding:12px 16px;font:inherit;cursor:pointer;text-decoration:none;display:inline-block;margin:4px 0}
#approve,#download{background:#afff79;color:#14280c;font-weight:600}#revoke{color:#ffbdbd}
h2{font-size:18px;margin:20px 0 8px}ol{padding-left:22px;margin-top:12px}li{margin:8px 0}
code{font:14px ui-monospace,monospace;overflow-wrap:anywhere;user-select:all}
.endpoint{background:#10141a;padding:14px 16px;border-radius:12px}
#copy{background:#afff79;color:#14280c;font-weight:600;margin-right:5px}
hr{border:0;border-top:1px solid #343a44;margin:24px 0}
</style></head>
<body><main>
<header>Watch Apps · Кабинет разработчика</header>
<h1>{{ $desktop ? 'Подключить приложение на компьютере?' : ($pending ? 'Подключить ChatGPT?' : 'Watch Apps в ChatGPT') }}</h1>
@unless ($pending)
<p>Смотрите продажи, отвечайте на отзывы, редактируйте черновики и загружайте файлы циферблатов из чата. Публикация циферблатов остаётся в кабинете.</p>
<p>Для подключения нужны подтверждённая почта, заполненная анкета и одобрение администратора Watch Apps.</p>
<h2>Подключение без настройки MCP</h2>
<p>Плагин Watch Apps от Chester LAB. Установочный архив содержит инструкции и адрес сервера. Для доступа к данным каждый разработчик отдельно подтверждает вход.</p>
<p id="status" role="status">Проверяем вход…</p>
<div id="install" hidden>
<button type="button" id="download">Скачать плагин · ZIP</button>
<span id="package-status" role="status"></span>
</div>
<ol>
<li>Войдите в Watch Apps и скачайте ZIP. Оставьте архив в исходном виде.</li>
<li>В веб-версии ChatGPT откройте Plugins, выберите <b>Add ZIP file</b> и загрузите <b>watch-apps.zip</b>. Установите Watch Apps и подтвердите вход на dev.watchapps.ru, когда ChatGPT предложит подключение.</li>
<li>В новом чате выберите @Watch Apps и попросите «Покажи продажи и доход за прошлую неделю». Для проверки достаточно доступа на чтение.</li>
</ol>
<a href="https://chatgpt.com/plugins" target="_blank" rel="noopener noreferrer">Открыть плагины ChatGPT ↗</a>
<p><small>Импорт ZIP зависит от настроек ChatGPT. Копии обновляются вручную. Если вы видите только навык, проверьте доступность подключения и права рабочего пространства. <a href="https://help.openai.com/en/articles/20001256-plugins-in-chatgpt" target="_blank" rel="noopener noreferrer">Справка OpenAI ↗</a></small></p>
<details><summary>Подключить сервер вручную</summary>
<div class="endpoint"><code id="endpoint">https://api.watchapps.ru/mcp</code></div>
<button id="copy">Скопировать адрес</button>
<a href="https://chatgpt.com/plugins" target="_blank" rel="noopener noreferrer">Открыть ChatGPT ↗</a>
<ol>
<li>В разделе Plugins нажмите «+» и выберите Add custom MCP server.</li>
<li>Укажите название Watch Apps и описание «Циферблаты и статистика». Вставьте адрес сервера и выберите OAuth с автоматической регистрацией клиента (DCR).</li>
<li>Проверьте разрешения, нажмите Create as a plugin и подключите свой аккаунт разработчика. Можно разрешить только чтение.</li>
<li>В чате выберите @Watch Apps и напишите «Покажи мои продажи за прошлую неделю».</li>
</ol>
</details>
<details><summary>Как работать с отзывами</summary>
<p>Разрешите чтение отзывов или добавьте управление ответами. Если подключались раньше, обновите инструменты в ChatGPT и повторно авторизуйтесь с новыми правами.</p>
<p>Пример запроса — «Покажи отзывы без ответа и предложи тексты ответов». Публикация и правка ответа могут отправить уведомление автору. Удалять можно только свои ответы. Жалобы рассматривает модератор.</p>
</details>
<details><summary>Как загрузить новый циферблат</summary>
<p>Приложите файлы по отдельности или одним ZIP. Укажите название, описание, категорию, пакет APK и цену с валютой. При желании задайте процент и даты скидки. Для бесплатной модели явно укажите, что она бесплатная.</p>
<p>В ZIP положите подписанный APK, icon.png и папки gallery/ (2–8 промо), watch/ (1–8 снимков для примерки). По желанию добавьте animated-icon.webp, папку aod/ (до 6 снимков) и push.png. Нумеруйте файлы в порядке показа.</p>
<p>Попросите «Создай черновик для России и СНГ, проверь все файлы и верни ссылку». Для платной модели нужны одобренные реквизиты и принятая действующая оферта.</p>
</details>
<small>Возможность добавлять MCP-серверы зависит от настроек ChatGPT. <a href="https://developers.openai.com/plugins/deploy/connect-chatgpt" target="_blank" rel="noopener noreferrer">Инструкция OpenAI ↗</a></small>
<hr>
<h2 id="support">Поддержка Watch Apps</h2>
<p>Если подключение не удалось, укажите версию ChatGPT и текст ошибки. Не отправляйте пароли, токены или ссылки входа.</p>
<small><a href="mailto:support@watchapps.ru">support@watchapps.ru</a> · <a href="https://watchapps.ru/privacy-policy">Конфиденциальность</a> · <a href="https://watchapps.ru/terms-of-service">Условия</a></small>
<h2>Управление доступом</h2>
@endunless
@if ($pending)
<p id="status" role="status">Проверяем вход…</p>
@endif
<div id="login" hidden><a href="/dev/login" target="_blank" rel="noopener">Войти в Watch Apps</a>
<button id="retry">Проверить вход</button></div>
<section id="actions" hidden>
@if ($pending)
@if ($desktop)
<p>Разрешайте доступ только для входа, который вы сами начали на этом компьютере. После подтверждения браузер вернёт вас в локальное приложение. Если вам прислали ссылку на вход, нажмите «Отмена».</p>
@endif
<ul>
@if (str_contains($scope, 'watchfaces.read'))
<li>Читать ваши карточки, статистику и доход.</li>
@endif
@if (str_contains($scope, 'drafts.write'))
<li>Создавать черновики, менять их текст и добавлять файлы в фоне.</li>
@endif
@if (str_contains($scope, 'reviews.read'))
<li>Читать отзывы на ваши циферблаты, оценки и статусы жалоб.</li>
@endif
@if (str_contains($scope, 'reviews.write'))
<li>Публиковать, менять и удалять ваши ответы, отправлять жалобы модератору. Автор отзыва может получить уведомление.</li>
@endif
</ul>
<p>{{ $desktop ? 'Локальное приложение' : 'ChatGPT' }} получит доступ на срок до 30 дней. Публикация и удаление циферблатов, рассылки и удаление чужих отзывов недоступны. Подтверждайте только подключение, которое начали сами.</p>
<button id="approve">Разрешить</button> @if (str_contains($scope, '.write') && str_contains($scope, '.read'))
<button id="read">Только чтение</button>
@endif
<button id="deny">Отмена</button>
<p><small>Отозвать доступ можно на dev.watchapps.ru/api/mcp/access</small></p>
@else
<p>Отзыв отключит все подключения ChatGPT и локальных приложений к этому аккаунту. Уже сохранённые черновики останутся в кабинете.</p>
<button id="revoke">Отозвать доступ ChatGPT</button>
@endif
</section>
</main>
<script nonce="{{ $nonce }}">
const el = id => document.getElementById(id);
el('copy')?.addEventListener('click',async () => {
    try {
        await navigator.clipboard.writeText(el('endpoint').textContent);
        el('copy').textContent='Адрес скопирован';
    } catch { el('copy').textContent='Выделите адрес выше'; }
});
const install = el('install');
if (install) install.before(el('login'));
el('download')?.addEventListener('click', () => act('download'));
let session;
async function act(action) {
    if (action !== 'download') {
        el('actions').hidden = el('login').hidden = true;
        if (install) install.hidden = true;
    }
    const token = localStorage.getItem('wa_token') || sessionStorage.getItem('wa_token');
    if (action !== 'account' && token !== session) return act('account');
    try {
        if (!token) throw Error();
        if (action === 'download') {
            el('download').disabled = true;
            el('package-status').textContent = 'Готовим файл…';
        }
        const response = await fetch('/api/mcp/decision', {
            method:'POST', headers:{'Content-Type':'application/json',Accept:'application/json',Authorization:'Bearer '+token},
            body:JSON.stringify({action,pending:'{{ $pending }}'})
        });
        if (response.status === 401 || response.status === 403) {
            if (install) install.hidden = true;
            el('actions').hidden = true;
            if (response.status === 401) return actWithoutSession();
            el('status').textContent='Подключить ChatGPT может только одобренный разработчик с подтверждённой почтой и завершённой анкетой. Проверьте статус в кабинете.';
            el('login').hidden = false;
            return;
        }
        if (response.status === 400) {
            el('status').textContent='Запрос устарел. Начните подключение заново в ChatGPT.';
            return;
        }
        if (!response.ok) throw Error();
        if (action === 'download') {
            if (!response.headers.get('Content-Type')?.startsWith('application/zip')) throw Error();
            const file = await response.blob();
            const a = document.createElement('a');
            a.href = URL.createObjectURL(file);
            a.download = 'watch-apps.zip';
            document.body.append(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(a.href),60000);
            el('package-status').textContent='Загрузка началась';
            return;
        }
        const data = await response.json();
        if (data.redirect) return location.replace(data.redirect);
        if (data.revoked) { el('status').textContent='Доступ отозван.'; return; }
        session = token;
        el('status').textContent = 'Аккаунт · '+data.account;
        el('actions').hidden = false;
        if (install) install.hidden = false;
    } catch {
        if (action === 'download' && token) {
            el('package-status').textContent='Не удалось скачать архив. Повторите попытку или напишите в поддержку.';
        } else actWithoutSession();
    } finally {
        if (install) el('download').disabled = false;
    }
}
function actWithoutSession() {
    el('login').hidden = false;
    el('status').textContent='Войдите как разработчик с опцией «Оставаться в системе», затем вернитесь сюда и проверьте вход.';
}
for (const id of ['approve','read','deny','revoke','retry']) el(id)?.addEventListener('click',()=>act(id==='retry'?'account':id));
act('account');
</script></body></html>
