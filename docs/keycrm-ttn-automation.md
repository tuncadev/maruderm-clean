# KeyCRM TTN automation and box choice

Owner decisions 2026-10-20/21. Nova Poshta TTN work happens inside KeyCRM automations
(`hzlglobal2026.keycrm.app` → Налаштування → Додатково → Автоматизація); WordPress only chooses the box.
No code here calls the Nova Poshta API. KeyCRM cannot edit a TTN: changes are delete + create.

Owner exception **2026-10-27**: a separate Rozetka Marketplace shipment automation is authorized because
KeyCRM's native automatic-TTN action supports Nova Poshta branches only. See
[Rozetka shipment automation](rozetka-shipment-automation.md). Do not substitute the independent Rozetka Delivery
provider for the source-linked Marketplace integration. Existing Nova Poshta automations remain unchanged.

## Box choice (WordPress → KeyCRM tag)

MU-plugin `maruderm-keycrm-box-tagger.php`, priority 5 on the five-minute `maruderm_keycrm_sync_new_ttn_statuses`
host hook, disabled until `maruderm_keycrm_box_tagger_enabled` is true. It reads the newest KeyCRM orders and tags
those from sources 2/3/7/8/9 in stages 1/2/4/20 with Nova Poshta delivery, no TTN and no box tag yet.

| Box | Inner size (cm) | KeyCRM tag | Shipment template |
| --- | --- | --- | --- |
| Small | 12 × 15 × 9 | 5 «Коробка: мала» | 1 «Мала коробка 15×12×9» |
| Big | 25 × 17 × 9 | 6 «Коробка: велика» | 2 «Велика коробка 25×17×9» |
| Manual | — | 7 «Коробка: вручну» | none: no automatic TTN |

Rule: small for at most 2 units that all fit it; big for 3+ units or any item too long for the small box; manual
when the units overfill the big box (sum of quantity / per-product grid capacity > 1). Product sizes come from the
KeyCRM offer (product box sizes). Missing sizes → big, flagged in the admin notice. The original templates had no
weight; on 2026-10-27 the live template weights were 0.8/1.8, with the UI displaying a misleading gram label.
Do not multiply stored weights by 1000 based on that label: existing carrier documents use kilograms.
A manager may change the box tag within the 10-minute delay.

Read-only preview: `wp keycrm-box preview`. Tests: `php scripts/test-keycrm-box-tagger.php`.

## KeyCRM triggers

Common TTN guards: sources Website/Prom/Rozetka/Kasta/Eva, no tracking code, Nova Poshta, not tagged 3
«Без авто-ТТН». Rozetka-delivery orders arrive with an `RM…` number and are never touched. Delayed triggers check
their conditions when they run (KeyCRM help), so the box tag set by WordPress is seen.

| ID | Name | Event / delay | Extra conditions | Action |
| --- | --- | --- | --- | --- |
| 13 / 22 | ТТН авто: накладений платіж (мала / велика) | status 1/2, 10 min | status 1/2, payment type 6/13, not paid, tag 5 / 6 | TTN, cash on delivery, template 1 / 2 |
| 14 / 23 | ТТН авто: оплата отримана (мала / велика) | payment → paid, 10 min | status 1/2/4/20, tag 5 / 6 | TTN without COD, template 1 / 2 |
| 15 / 24 | ТТН авто: замовлення вже оплачене (мала / велика) | status 1/2/20, 10 min | paid, tag 5 / 6 | TTN without COD, template 1 / 2 |
| 16 | ТТН: скасовано — видалити ТТН | status 19 | has TTN, Nova Poshta | task «Видаліть ТТН» + tag 4 |
| 17 | ТТН: оплату змінено — перестворити ТТН | payment → paid | has TTN, status 8/9 | task «Перестворіть ТТН без післяплати» |
| 18 | ТТН контроль: не створено (накладений платіж) | status 1/2, 30 min | no TTN, COD, not paid | task «ТТН не створено автоматично» |
| 19 | ТТН контроль: не створено (оплачено) | payment → paid, 30 min | no TTN, status 1/2/4/20 | same task |
| 20 | ТТН контроль: посилку не передано 2 дні | status 8, 2 days | still 8, Nova Poshta | task |
| 21 | Оплата не надійшла 24 год | status 1, 24 h | not paid, not COD, status 1/2/4 | task |

Tasks go to Aydın Ferdi Akaydın (user 3). Nova Poshta defaults: payment control (NovaPay) on, description from
product names, recipient pays, Cargo, dispatch cut-off 18:00 (later TTNs get tomorrow's date).

KeyCRM's internal API ignores `is_active: false` on create; disable new triggers in the same step and read back.

Planned SMS changes (owner-approved, apply in KeyCRM): template 4 text «Ваше замовлення відправлено!»; trigger 12
on status 10 only; triggers 11/12 sources include Kasta 8 and Eva 9; website webhook trigger 1 event statuses
1/2/4/8/9/10/12/19/20.
