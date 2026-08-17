## ADDED Requirements

### Requirement: Toman magnitude disambiguation

When a user states an amount as bare «X تومن» (or «X» with the unit elided) without an explicit unit word (`هزار`, `میلیون`, `میلیارد`), the transaction-extraction stage SHALL resolve the true magnitude from the transaction object before emitting `amount`. It SHALL NOT record the literal digit X as a clean toman amount. The resolution SHALL follow, in order: (1) explicit units, when present, take absolute priority; (2) the transaction object is matched to the price-anchoring reference table and X is placed as the most-significant digits in the middle of that object’s toman range; (3) no resolved amount below 1,000 tomans is ever emitted as a clean transaction; (4) when two magnitudes are equally plausible for an object, the lower one is chosen; (5) when the object is absent from the table, the model falls back to general price knowledge using the same magnitude logic. A resolved amount that cannot be confidently placed in any range SHALL be flagged ambiguous (`requires_confirmation=true`), never silently recorded.

#### Scenario: Bare «10 تومن» for a car sale resolves to milliard magnitude, not the literal 10
- **WHEN** the user sends «ماشینو ۱۰ تومن فروختم»
- **THEN** the extracted intent carries an income `amount` in the milliard-magnitude range derived from the car entry of the price-anchoring table — never the literal `10`

#### Scenario: Bare «10 تومن» for rent resolves to the million magnitude
- **WHEN** the user sends «۱۰ تومن اجاره دادم»
- **THEN** the extracted intent carries an expense `amount` of 10,000,000 tomans (rent range 5,000,000–50,000,000; «10» placed as 10,000,000), never the literal `10`

#### Scenario: Bare «10 تومن» for salary resolves to the million magnitude
- **WHEN** the user sends «۱۰ تومن حقوق گرفتم»
- **THEN** the extracted intent carries an income `amount` of 10,000,000 tomans (salary range 5,000,000–50,000,000), never the literal `10`

#### Scenario: Bare «10 تومن» for bread resolves to the thousand magnitude
- **WHEN** the user sends «۱۰ تومن نون خریدم»
- **THEN** the extracted intent carries an expense `amount` of 10,000 tomans (bread range 5,000–50,000)

#### Scenario: Explicit units override context guessing
- **WHEN** the user sends «۵۰۰ هزار تومن شارژ خریدم»
- **THEN** the extracted amount is exactly 500,000 tomans — no magnitude inference is performed because the explicit `هزار` unit is present

#### Scenario: Ambiguous magnitude is flagged, not silently recorded
- **WHEN** a bare «X تومن» amount cannot be confidently placed in the object’s price range
- **THEN** the intent carries `requires_confirmation=true` and the system asks the user to confirm the magnitude, rather than persisting a guessed value as a clean transaction

### Requirement: Price-anchoring reference in the transaction prompt

The Persian transaction-analysis prompt SHALL include a curated price-anchoring table mapping common Iranian goods and services (bread, milk, taxi, fuel, mobile top-up, utility bills, rent, house, car, salary, loan, etc.) to their approximate real-world toman price ranges, plus a worked-example block showing how a bare «X تومن» resolves against the table. The table and examples SHALL be present in both the OpenAI and Gemini prompt variants. The prompt SHALL instruct the model to use this table as the primary magnitude reference and to fall back to general price knowledge only for objects not in the table.

#### Scenario: Prompt carries the anchoring table
- **WHEN** the transaction-analysis system prompt is rendered
- **THEN** it contains the price-anchoring table with toman ranges for at least bread, taxi, fuel, rent, car, and salary, and a worked example mapping «۱۰ تومن ماشین» to a milliard-magnitude amount

#### Scenario: Gemini variant carries the same table
- **WHEN** the Gemini prompt variant is rendered (the configured schema provider is `gemini`)
- **THEN** it contains the same price-anchoring table and magnitude rules as the OpenAI variant, in addition to its null-default note
