# Rozetka ↔ KeyCRM order stages

Verified 2026-09-23. Rozetka source ID **7**, website source **2**, Prom source **3**.

## Ownership and native outbound rules

| KeyCRM ID | Ukrainian display | Rozetka outbound ID |
| --- | --- | --- |
| 1 | Нове замовлення | 26 — Обробляється менеджером |
| 2 | Комплектується. Дані підтверджені | 2 |
| 4 | Очікує отримання оплати | 55 |
| 20 | Оплачено | 2 (processing only, no payment mutation) |
| 8 | ТТН створено | 2 (tracking may be sent only once assembling is reached) |
| 9 | Готове до відправлення | 3 (requires TTN) |
| 10 | Доставляється | None: owned by Rozetka |
| 12 | Замовлення виконано | None: owned by Rozetka |
| 19 | Скасовано | None: owned by Rozetka; retain actual marketplace reason |

No group defaults. Rozetka enforces allowed transitions; never force a skipped stage.
The native source sends tracking at 8/9 only. This integration never creates or
replaces TTNs, writes Rozetka orders, or writes payment/refund/product/stock fields.
KeyCRM's own automations can still affect payment metadata after cancellation.
KeyCRM reserves names for IDs 1/12/19; custom six stage names are Ukrainian.
WooCommerce display labels are Ukrainian and retain existing slugs/IDs.

## Reconciliation and operations

MU-plugin: `maruderm-rozetka-status-sync.php`. It runs after the existing shipment
runner on `maruderm_keycrm_sync_new_ttn_statuses` (host cron every five minutes).
Disabled until `maruderm_rozetka_status_sync_enabled` is true. The original carrier
synchronizer yields source7 to this policy while enabled; website and Prom stay intact.

Credentials: existing WooCommerce KeyCRM option; server-only ignored project env
`ROZETKA_API_BASE_URL`, `ROZETKA_SYNC_USERNAME`, `ROZETKA_SYNC_PASSWORD`.
The username/password are the verified seller login (not the separate old API login).
Auth uses POST /sites with a base64 password; token cached 12 hours, refreshed once
on expired sessions. Never put credentials in source or logs.

Ten CRM orders per run; all pages are visited using a persisted cursor, including
terminal orders so later returns/conflicts are visible. Larger accounts may require
multiple five-minute runs for a complete sweep. Requests are paced at >=1.1 seconds;
401/403/429 stop the batch. No immediate write retries. Fresh reads validate source,
CRM ID, Rozetka ID, unchanged CRM stage and marketplace status/date before PUT;
readback verifies the intended stage. Concurrent edits between final read and write
cannot be made atomic across these APIs; conflicts seen during reads are preserved.

Runtime report: option `maruderm_rozetka_status_sync_state`; review/error rows appear
as Ukrainian WooCommerce administrator notices, with IDs and no buyer data.
Unknown future IDs, changed status groups, disabled statuses, return/refund/partial
outcomes and terminal conflicts require review. They never silently become Completed.

Read-only preview (do not invoke `run` for a preview):

```sh
wp eval 'echo wp_json_encode((new Maruderm_Rozetka_Status_Synchronizer())->reconcile(new Maruderm_Rozetka_Status_Client(), true));'
```

The existing delivery method2 was non-integrated at audit. Native Rozetka Marketplace
requires a source7 sender returned by `/delivery/rozetka/init/7`. It returned null;
finish the sender setup before claiming native TTN creation/tracking is connected.
Use Marketplace for Rozetka orders, not the separate Rozetka Delivery provider.

## Complete numeric coverage

41 automatic mappings, 16 CRM-owned preparation states, 29 review-only states.
The 86-row dictionary is a reviewed snapshot; no inference from group2=completed
or group3=canceled is permitted. Return/refund and partial statuses are exceptions.

| Rozetka ID | Ukrainian status | Handling / KeyCRM ID |
| --- | --- | --- |
| 1 | Нове замовлення | KeyCRM controls |
| 2 | Комплектується. Дані підтверджені | KeyCRM controls |
| 3 | Передано до служби доставки | 10 |
| 4 | Доставляється | 10 |
| 5 | Очікує в пункті самовивозу | 10 |
| 6 | Замовлення виконано | 12 |
| 7 | Не оброблено продавцем протягом дня | KeyCRM controls |
| 10 | Відправлення протерміновано | Manual review |
| 11 | Не прийшов за замовленням | 19 |
| 12 | Відмова при отриманні | 19 |
| 13 | Скасовано адміністратором | 19 |
| 15 | Некоректна ТТН | Manual review |
| 16 | Немає в наявності/ брак | 19 |
| 17 | Не влаштовують умови оплати | 19 |
| 18 | Не вдалося зв'язатися | 19 |
| 19 | Замовлення повернено | Manual review |
| 20 | Товар не підходить за характеристиками | 19 |
| 24 | Скасування. Не влаштовує доставка | 19 |
| 25 | Тестове замовлення | 19 |
| 26 | Обробляється менеджером | KeyCRM controls |
| 27 | Потребує доукомплектації | KeyCRM controls |
| 28 | Неправильні контактні дані | 19 |
| 29 | Ціна змінилася | 19 |
| 30 | Вичерпано термін резерву | 19 |
| 31 | Скасування. Створено дублююче замовлення | 19 |
| 32 | Скасування. Не влаштовує розгрупування замовлення | Manual review |
| 33 | Умови доставки не влаштовують | 19 |
| 34 | Скасування. Не влаштовує перевізник, спосіб доставки | Manual review |
| 35 | Скасування. Не влаштовує термін доставки | Manual review |
| 36 | Скасування. Клієнт хоче безготівкову оплату. У продавця немає такої можливості | Manual review |
| 37 | Передоплата не влаштовує | 19 |
| 38 | Не влаштовує товар | 19 |
| 39 | Скасування. Не підійшли характеристики товару (колір, розмір) | Manual review |
| 40 | Клієнт передумав | 19 |
| 41 | Скасування. Придбав на іншому сайті | Manual review |
| 42 | Немає в наявності | 19 |
| 43 | Брак | 19 |
| 44 | Скасування. Фейкове замовлення | Manual review |
| 45 | Скасовано покупцем | 19 |
| 46 | Відновлено під час продзвонювання | Manual review |
| 47 | Планується повторний дзвінок | KeyCRM controls |
| 48 | Обробляється менеджером (2-й раз не вдалось зв'язатися) | KeyCRM controls |
| 49 | Повторне замовлення | 19 |
| 50 | Клієнт не оплатив | 19 |
| 51 | У кредиті відмовлено | 19 |
| 52 | Нове замовлення за 1 клік | KeyCRM controls |
| 53 | Очікує підтвердження клієнтом | KeyCRM controls |
| 54 | Опрацьовано автоматично | KeyCRM controls |
| 55 | Очікує отримання оплати | KeyCRM controls |
| 56 | Комплектується перевізником | Manual review |
| 57 | Заплановано доставку | Manual review |
| 58 | Передано до служби доставки в Польщі | 10 |
| 59 | На митному контролі | 10 |
| 60 | Передано до служби доставки в Україні | 10 |
| 61 | Заплановано передачу перевізникові | KeyCRM controls |
| 62 | Змінено дату видачі | Manual review |
| 63 | Обробляється службою доставки | 10 |
| 64 | Доставляється в місто отримувача | 10 |
| 65 | Перебуває в місті отримувача | 10 |
| 66 | Перебуває в місті отримувача | 10 |
| 67 | Видано кур'єру в місті отримувача | 10 |
| 68 | Отримано частково | Manual review |
| 69 | Змінено дату чи адресу доставки | Manual review |
| 70 | Планується повторний дзвінок (old) | KeyCRM controls |
| 71 | Скасування. Товар повернувся | Manual review |
| 72 | Скасування. Здійснено повернення коштів | Manual review |
| 73 | У черзі на отримання | 10 |
| 74 | Сьогодні закінчується термін резерву | KeyCRM controls |
| 75 | Скасування. Скасовано КЦ | 19 |
| 76 | Очікує клієнта у почтоматі | 10 |
| 77 | Скасування. Відмовлено банком | 19 |
| 78 | Змінено час видачі | Manual review |
| 79 | Очікує модерації КЦ | KeyCRM controls |
| 80 | Очікує отримання від продавця | KeyCRM controls |
| 81 | Прийнято від продавця | 10 |
| 82 | Знаходиться в РЦ | 10 |
| 83 | Буде повернено відправнику | Manual review |
| 84 | Знаходиться у точці для повернення | Manual review |
| 85 | Повернено продавцю | Manual review |
| 86 | Очікується повернення товару | Manual review |
| 87 | Виконано. Минув термін обробки | Manual review |
| 88 | Втрачена перевізником | Manual review |
| 89 | Повернення доставляється до розподільчого центру | Manual review |
| 90 | Повернення знаходиться у розподільчому центрі | Manual review |
| 91 | Доставляється у точку повернення | Manual review |
| 92 | Планується повернення | Manual review |

## References

- https://help.keycrm.app/uk/getting-orders-and-goods-from-marketplaces/adding-rozetka-to-sources
- https://help.keycrm.app/uk/getting-orders-and-goods-from-marketplaces/nalashtuvannia-pravil-pieriemikannia-statusiv-dlia-rozetka-v-key-crm
- https://help.keycrm.app/uk/integrations-with-delivery-services/iak-pidkliuchiti-dostavku-v-tochki-vidachi-rozetka

Validation: offline policy/transport/race/idempotency regressions in
`scripts/test-rozetka-status-sync.php`, plus existing website status/payment suites.
