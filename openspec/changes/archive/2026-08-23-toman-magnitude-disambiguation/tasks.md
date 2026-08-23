## 1. Price-anchoring table injection

- [x] 1.1 Add a `priceAnchoringTable()` method to `TransactionAnalysisPrompt` returning the Section 9 table as a bullet list (object → toman price range), covering at least bread, milk, yogurt, cheese, tea, coffee, water, soda, sandwich, pizza, lunch, dinner, breakfast, restaurant, kebab, fast food, fruit, vegetables, nuts, sweets, ice cream, taxi, Snapp, Tapsi, bus, metro, fuel, diesel, parking, mobile top-up, internet, electricity bill, water bill, gas bill, phone bill, clothing, shoes, bag, perfume, cosmetics, book, stationery, toy, gold, mobile phone, laptop, headphones, rent, deposit, house, land, car, motorcycle, car repair, insurance, doctor, medicine, dentist, lab test, glasses, barber, gym, cigarettes, salary, freelance, sale, gift, loan
- [x] 1.2 Add a `PRICE_TABLE` placeholder to the `systemPrompt()` heredoc and replace it in the existing `str_replace` (alongside `TODAY_GREGORIAN` / `CATEGORIES`)
- [x] 1.3 Confirm `geminiSystemPrompt()` receives the table automatically (it delegates to `systemPrompt()`) — no separate edit needed

## 2. Disambiguation rules and worked examples

- [x] 2.1 Add the magnitude rules block to `systemPrompt()` immediately after the table: (1) explicit `هزار`/`میلیون`/`میلیارد` takes priority; (2) bare «X تومن» → look up the object in the table, place X as the most-significant digits in the middle of the range; (3) never emit an amount below 1,000 tomans; (4) when torn between two magnitudes pick the lower; (5) object not in table → fall back to general price knowledge using the same logic
- [x] 2.2 Add a worked-example block to `systemPrompt()`: «۱۰ تومن نون» → 10,000; «۱۰ تومن بنزین» → 100,000; «۱۰ تومن رستوران» → 100,000; «۱۰ تومن ماشین» → 1,000,000,000; «۱۰ تومن اجاره» → 10,000,000; «۱۰ تومن حقوق» → 10,000,000; «۵۰ هزار تومن» → 50,000 (explicit, no guessing)
- [x] 2.3 Restate the unplaceable-magnitude rule: when a bare «X تومن» cannot be confidently placed, set `requires_confirmation=true` and put `amount` in `missing_information` — do NOT emit a clean integer

## 3. Test reconciliation

- [x] 3.1 Reconcile `LiveScenarioIntentTest::test_ten_toman_car_sold_is_ten_milliard` to assert 1,000,000,000 (1 milliard) per the car row of the price-anchoring table + Rule 2 (see design Decision 2). Update its docblock to cite the table, not Section 3.4’s 10B value. Rename to `..._is_one_milliard` if desired.
- [x] 3.2 Confirm `test_ten_toman_rent_is_ten_million` (10,000,000) and `test_ten_toman_salary_is_ten_million` (10,000,000) already match the table — no change, just re-verify after the prompt change by re-running the live suite.

## 4. Verification (live, real LLM)

- [x] 4.1 Re-run `php artisan test --filter=LiveScenarioIntentTest` and confirm the magnitude cases (bread/rent/salary/car) now pass against the real endpoint, with no change to the explicit-unit cases (`test_explicit_five_hundred_thousand`, `test_twenty_million_salary`, `test_two_million_utility_bill`)
- [x] 4.2 Confirm the already-passing non-magnitude cases (sub-1000 flag, foreign currency, dispatch-other, reports) still pass — the prompt addition must not regress them
