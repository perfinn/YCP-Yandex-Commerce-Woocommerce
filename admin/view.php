<?php defined('ABSPATH') || exit; ?>
<div class="wrap yc">
    <h1 class="wp-heading-inline">YCP Яндекс</h1>
    <span class="yc-version">1.0.6</span>
    <hr class="wp-header-end">
    <nav aria-label="Шаги настройки">
        <?php foreach ($steps as $n => $label): ?>
            <a href="<?php echo esc_url(self::url($n)); ?>" <?php if ($step === $n) echo 'aria-current="step"'; ?>>
                <span class="<?php echo $done[$n] ? 'ok' : ''; ?>"><?php echo $done[$n] ? '✓' : (int)$n; ?></span>
                <?php echo esc_html($label); ?>
                <?php if ($done[$n]): ?><span class="screen-reader-text"> — выполнено</span><?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>
    <div class="yc-shell">
        <section class="yc-panel">
            <?php if ($flash): ?>
                <div role="status" class="yc-note <?php echo esc_attr($flash['status'] === 'error' ? 'warning' : $flash['status']); ?>"><?php echo wp_kses_post($flash['message']); ?></div>
            <?php endif; ?>
            <?php if ($step === 1): ?>
                <h2>Проверка магазина</h2>
                <p>Для приёма заказов из Яндекса нужны WooCommerce и HTTPS. Проверьте настройки перед подключением.</p>
                <div class="yc-list">
                <?php foreach ([
                    [$wc, 'WooCommerce', $wc ? 'Плагин активен' : 'Установите и активируйте WooCommerce в разделе «Плагины».', admin_url('plugins.php')],
                    [$https, 'Защищённое соединение', $https ? 'Сайт использует HTTPS' : 'Подключите SSL у хостинга и проверьте адрес сайта в настройках.', admin_url('options-general.php')],
                    [(bool)get_option('permalink_structure'), 'Постоянные ссылки', get_option('permalink_structure') ? 'Читаемые ссылки включены' : 'Если проверка вернёт 404, откройте настройки постоянных ссылок и нажмите «Сохранить изменения».', admin_url('options-permalink.php')],
                ] as [$valid, $name, $desc, $link]): ?>
                    <div class="yc-row"><span class="<?php echo $valid ? 'ok' : 'warn'; ?>"><?php echo $valid ? '✓' : '!'; ?></span>
                        <div><strong><?php echo esc_html($name); ?></strong><small><?php echo esc_html($desc); ?></small></div>
                        <?php if (!$valid): ?><a href="<?php echo esc_url($link); ?>" target="_blank" rel="noopener">Открыть ↗</a><?php endif; ?>
                    </div>
                <?php endforeach; ?>
                </div>
                <p class="yc-note">Подготовьте адрес и телефон склада, доступ к кабинету Яндекс Товаров и товар из вашего фида для проверки.</p>
                <div class="yc-actions">
                    <a class="yc-btn" href="<?php echo esc_url(self::url(2)); ?>">Заполнить склад</a>
                    <a href="<?php echo esc_url(self::url(1)); ?>">Проверить ещё раз</a>
                </div>
            <?php elseif ($step === 2): ?>
                <h2>Склад отгрузки</h2>
                <p>Яндекс получит эти данные при проверке подключения. Плагин передаёт один склад.</p>
                <?php self::form('warehouse'); ?>
                <?php foreach (['title' => ['Название склада', 'Основной склад'], 'address' => ['Полный адрес', 'Город, улица, дом, строение'], 'phone' => ['Телефон', '+7 000 000-00-00'], 'description' => ['Описание · необязательно', 'Часы работы, вход или ориентир']] as $name => [$label, $hint]): ?>
                    <label class="yc-field"><?php echo esc_html($label); ?>
                        <input type="<?php echo $name === 'phone' ? 'tel' : 'text'; ?>" name="<?php echo esc_attr($name); ?>" placeholder="<?php echo esc_attr($hint); ?>" value="<?php echo esc_attr($wh[$name]); ?>" <?php if ($name !== 'description') echo 'required'; ?>>
                    </label>
                <?php endforeach; ?>
                    <label><input type="checkbox" name="self_pickup" value="1" <?php checked($wh['self_pickup'], '1'); ?>> Покупатели могут забрать заказ со склада</label>
                    <?php if ($seen || $verified): ?><p class="yc-note">После изменения данных нужно повторить проверку подключения и заказа.</p><?php endif; ?>
                    <div class="yc-actions"><button class="yc-btn">Сохранить и продолжить</button></div>
                </form>
            <?php elseif ($step === 3): ?>
                <h2><?php echo $token ? 'Токен магазина сохранён' : 'Создайте токен магазина'; ?></h2>
                <p>По этому ключу магазин принимает запросы Яндекса. На следующем шаге вы скопируете его в поле «Токен доступа».</p>
                <div class="yc-note <?php echo $legacy ? 'warning' : ''; ?>">
                    <strong><?php echo $legacy ? 'Похоже, сейчас указан API-токен Яндекса.' : 'Какой ключ нужен?'; ?></strong>
                    Создайте токен здесь. Раздел «Токены API» в Яндексе предназначен для исходящих запросов, которые этот плагин не отправляет.
                </div>
                <?php if ($token): ?>
                    <p>Если подключение уже работает, оставьте текущий ключ.</p>
                    <a class="yc-btn" href="<?php echo esc_url(self::url(4)); ?>">Перейти к подключению</a>
                    <details><summary>Заменить токен магазина</summary>
                    <p>После замены запросы со старым ключом перестанут проходить. Сразу обновите ключ в Яндексе.</p>
                <?php endif; ?>
                <?php self::form('key'); ?>
                    <?php if ($token): ?><label><input type="checkbox" name="confirm" required> Подтверждаю замену действующего ключа</label><?php endif; ?>
                    <details><summary>У меня уже есть токен магазина</summary>
                        <label class="yc-field">Существующий токен<input type="password" name="key" autocomplete="new-password" minlength="16" maxlength="256"></label>
                        <small>Оставьте поле пустым для автоматической генерации.</small>
                    </details>
                    <button class="yc-btn" id="yc-generate">Создать и сохранить токен</button>
                </form>
                <?php if ($token): ?></details><?php endif; ?>
            <?php elseif ($step === 4): ?>
                <h2>Подключение к Яндекс Товарам</h2>
                <p>Откройте настройки интеграции YCP в кабинете Яндекс Товаров. Выберите подключение по API и заполните два поля с теми же названиями.</p>
                <?php if (!$done[1] || !$done[2] || !$done[3]): ?>
                    <p class="yc-note warning">Завершите шаги без галочки.
                        <?php foreach ([1, 2, 3] as $previous): if (!$done[$previous]): ?>
                            <a href="<?php echo esc_url(self::url($previous)); ?>"><?php echo esc_html($steps[$previous]); ?></a>
                        <?php endif; endforeach; ?></p>
                <?php endif; ?>
                <?php foreach (['url' => ['URL для API', $endpoint], 'token' => ['Токен доступа', $token]] as $id => [$label, $value]): ?>
                    <div class="yc-field"><label for="yc-<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label>
                        <div class="yc-copy">
                            <input id="yc-<?php echo esc_attr($id); ?>" readonly autocomplete="off" type="<?php echo $id === 'token' ? 'password' : 'text'; ?>" value="<?php echo esc_attr($value); ?>">
                            <?php if ($id === 'token' && $token): ?><button type="button" class="yc-light" id="yc-show">Показать</button><?php endif; ?>
                            <?php if ($value !== ''): ?><button type="button" class="yc-light" data-copy="yc-<?php echo esc_attr($id); ?>">Копировать</button><?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
                <small id="yc-feedback" role="status">Вставляйте токен без слова Bearer. Не отправляйте его в поддержку.</small>
                <?php if (!$token): ?><a class="yc-btn" href="<?php echo esc_url(self::url(3)); ?>">Создать токен</a>
                <?php else: ?>
                    <p>В Яндексе нажмите «Проверить подключение». Затем вернитесь сюда и обновите статус.</p>
                    <div class="yc-actions"><a class="yc-btn" target="_blank" rel="noopener noreferrer" href="https://merchants.yandex.ru/">Открыть Яндекс Товары ↗</a>
                    <a class="yc-light" href="<?php echo esc_url(self::url(4)); ?>">Обновить статус</a></div>
                    <div class="yc-note <?php echo $seen ? 'success' : ''; ?>">
                        <?php echo $seen ? 'Получен запрос складов с верным токеном · ' . esc_html($seen) . '. Теперь проверьте заказ.' : 'Ожидаем запрос складов. Если Яндекс сообщает об ошибке, откройте журнал ниже.'; ?>
                    </div>
                    <?php self::form('test'); ?>
                        <button class="yc-light">Самопроверка сайта</button>
                        <small>Сайт запросит список складов у самого себя. Это не подтверждает подключение в Яндексе.</small>
                    </form>
                    <a class="yc-btn" href="<?php echo esc_url(self::url(5)); ?>">Проверить заказ</a>
                <?php endif; ?>
            <?php else: ?>
                <h2><?php echo $count === 5 ? 'Настройка завершена' : 'Проверка заказа'; ?></h2>
                <?php if ($verified): ?><p class="yc-note success">Вы подтвердили заказ №<?php echo (int)$verified; ?>. <?php if ($count < 5) echo 'Завершите оставшиеся шаги в меню.'; ?></p><?php endif; ?>
                <ol>
                    <li>Выберите товар в наличии. Его ID в фиде должен совпадать с артикулом или ID товара в WooCommerce. Для модели с размерами проверьте, что при оформлении можно выбрать нужный размер.</li>
                    <li>Оформите заказ через Яндекс в тестовой среде. В рабочем магазине возможны реальное списание денег и отправка писем.</li>
                    <li>Обновите статус и сравните номер заказа в магазине, товары, доставку и итоговую сумму.</li>
                </ol>
                <div class="yc-note">Если стоимость рассчитывает плагин, курьерская доставка стоит 400 ₽. Собственных ПВЗ в плагине нет. Проверьте условия и регионы доставки в кабинете Яндекса.</div>
                <?php $order = $wc && $placed ? wc_get_order($placed) : false; ?>
                <?php if ($order && $order->get_meta('_ycp_order_id')): ?>
                    <p><strong>Последний оформленный заказ</strong> · <a target="_blank" rel="noopener" href="<?php echo esc_url($order->get_edit_order_url()); ?>">№<?php echo (int)$placed; ?> ↗</a> · <?php echo wp_kses_post($order->get_formatted_order_total()); ?> · <?php echo esc_html(wc_get_order_status_name($order->get_status())); ?></p>
                    <?php if ($order->has_status(['processing', 'completed']) && $verified !== $placed): ?>
                        <?php self::form('verify'); ?>
                        <input type="hidden" name="order" value="<?php echo (int)$placed; ?>">
                        <label><input type="checkbox" name="checked" required> Состав заказа и сумма совпадают</label>
                        <div class="yc-actions"><button class="yc-btn">Подтвердить проверку</button></div></form>
                    <?php endif; ?>
                <?php else: ?>
                    <p class="yc-note warning"><?php echo $created ? 'Создан заказ №' . (int)$created . '. Подтверждение оформления пока не получено. Проверьте checkout/placed и checkout/cancel в журнале.' : 'Оформленных заказов пока не видно. Найдите в журнале запросы checkout/basket/check, checkout и checkout/placed.'; ?></p>
                <?php endif; ?>
                <a class="yc-light" href="<?php echo esc_url(self::url(5)); ?>">Обновить статус</a>
            <?php endif; ?>
            <?php if ($step > 1): ?><footer><a href="<?php echo esc_url(self::url($step - 1)); ?>">← Назад</a></footer><?php endif; ?>
        </section>
        <aside>
            <div class="yc-meter">Настройка <strong><?php echo (int)$count; ?> из 5</strong></div>
            <progress aria-label="Выполнено шагов" max="5" value="<?php echo (int)$count; ?>"></progress>
            <dl>
                <dt>Сайт</dt><dd><?php echo esc_html(wp_parse_url(home_url(), PHP_URL_HOST)); ?></dd>
                <dt>Запрос складов</dt><dd><?php echo $seen ? esc_html($seen) : 'Ожидается'; ?></dd>
                <dt>Последний заказ YCP</dt><dd><?php echo $placed ? '№' . (int)$placed : 'Пока нет'; ?></dd>
            </dl>
            <a href="#yc-log" id="yc-open-log">Журнал запросов</a>
            <h3>Поддержка</h3>
            <a href="https://t.me/NikitaWebTeamLead" target="_blank" rel="noopener noreferrer">@NikitaWebTeamLead</a>
            <a href="mailto:info@perfinn.ru">info@perfinn.ru</a>
            <small>Укажите версию плагина и код ошибки. Не отправляйте токен и данные покупателей.</small>
        </aside>
    </div>
    <div id="yc-log"><?php self::render_log($log); ?></div>
    <details class="yc-guide">
        <summary>Почему кнопка «Купить» доступна не во всех городах?</summary>
        <p>При ошибке <code>no_delivery_options</code> откройте «Кнопка „Купить“» в Яндекс Товарах и нажмите «Настроить». Проверьте, что склад импортирован, активен и для него включена доставка в города из отчёта. Яндекс повторяет проверку каждые 8 часов.</p>
        <a href="https://yandex.ru/support/merchants/ru/buy-button" target="_blank" rel="noopener noreferrer">Справка Яндекса</a>
    </details>
</div>
