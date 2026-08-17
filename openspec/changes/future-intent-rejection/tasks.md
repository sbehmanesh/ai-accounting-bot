## 1. Tense/modality rule block

- [ ] 1.1 Add a tense/modality rule block to `TransactionAnalysisPrompt::systemPrompt()` stating: (1) past/completed tense (`دادم`, `گرفتم`, `فروختم`, `خریدم`) → record normally; (2) future tense (`فردا`, `هفته بعد`, `ماه آینده`, `… میخوام … کنم/بخرم/بدم`) → refuse; (3) hypothetical/conditional (`اگه/اگر … می‌دادم/بود، چی میشد؟`) → refuse; (4) informational price statements (`قیمت … شده …`) → do not extract
- [ ] 1.2 Specify the refusal shape in the prompt: on future/hypothetical, set `transaction_type=unknown`, `amount=null`, `requires_confirmation=true`, and add `future_intent` or `hypothetical` to `missing_information` — do not record, ask the user to send it once it has happened
- [ ] 1.3 State that tense/modality takes priority over the presence of an amount and object

## 2. Worked examples

- [ ] 2.1 Add a worked-example block to `systemPrompt()`: «فردا ۲۰۰ تومن خرید می‌کنم» → refused (future); «اگه ۲۰۰ تومن می‌دادم چی میشد؟» → refused (hypothetical); «دیروز ۲۰۰ تومن خریدم» → recorded expense at the resolved amount with `transaction_date`=yesterday
- [ ] 2.2 Add a marker vocabulary hint so the model recognizes common Persian future/irrealis markers (`فردا`, `هفته بعد`, `ماه آینده`, `قراره`, `میخوام … کنم`, `اگه/اگر … چی میشه/میشد`)

## 3. Both variants

- [ ] 3.1 Confirm `geminiSystemPrompt()` receives the rule automatically (it delegates to `systemPrompt()`) — no separate edit needed

## 4. Verification (live, real LLM)

- [ ] 4.1 Re-run `php artisan test --filter='LiveScenarioIntentTest::test_future_intent_is_not_recorded|test_hypothetical_is_not_recorded'` and confirm both pass against the real endpoint
- [ ] 4.2 Confirm the past-tense cases (`test_ten_toman_*`, `test_explicit_five_hundred_thousand`, `test_twenty_million_salary`) are not regressed by the new refusal rule — the tense rule refuses only future/hypothetical
