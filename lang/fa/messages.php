<?php

/**
 * Persian (فارسی) user-facing string catalog.
 *
 * All text the user reads comes from here. Logs may stay English. Keys are
 * grouped by feature for navigability. Strings containing :placeholders are
 * interpolated via trans_choice/__() helpers.
 */

return [

    /*
    |--------------------------------------------------------------------------
    | Greetings & menus
    */

    'start' => [
        'welcome' => 'سلام! 👋 به دستیار مالی هوشمندت خوش اومدی.'."\n".
            'خرج‌ها، درآمدها و قرض‌ها رو به زبان فارسی (متنی، صوتی یا عکس رسید) برام بفرست تا ثبتش کنم.'."\n".
            'مثلاً: «امروز ۵۰ هزار تومن تاکسی دادم» یا «به علی ۵۰۰ هزار تومن قرض دادم».',
        'help_hint' => 'برای دیدن راهنما /help رو بزن.',
    ],

    'help' => [
        'title' => 'راهنما',
        'body' => '📋 این کارا رو می‌تونی انجام بدی:'."\n".
            "\n".
            '🔹 دکمه‌های منو:'."\n".
            '  • 📋 لیست تراکنش‌ها — ۱۰ تراکنش آخر یا جست‌وجوی دلخواه'."\n".
            '  • 📊 گزارش حساب — گزارش امروز، دیروز، هفته، ماه یا بازه دلخواه'."\n".
            '  • 💰 بدهی‌ها و طلبکاری‌ها — ببین کی بهت بدهکاره و تو به کی'."\n".
            "\n".
            '🔹 ثبت تراکنش (متن، صدا یا عکس):'."\n".
            '• یه خرج ثبت کنی: «۳۰۰ هزار تومن برای بنزین دادم»'."\n".
            '• یه درآمد ثبت کنی: «حق‌الزحمه‌م رو گرفتم، ۲ میلیون»'."\n".
            '• قرض بدی/بگیری: «به رضا ۱ میلیون قرض دادم» یا «سینا ۵۰۰ هزار تومن بهم قرض داد»'."\n".
            "\n".
            '🔹 نکات:'."\n".
            '• با دکمه‌های «تأیید / ویرایش / لغو» می‌تونی قبل از ثبت اصلاح کنی.'."\n".
            '• گزارش‌های امروز، دیروز، هفته و ماه بدون هوش مصنوعی و سریع انجام می‌شن ⚡'."\n".
            '• گزارش دلخواه تا سقف یک سال محاسبه می‌شه.',
    ],

    'menu' => [
        // Primary reply keyboard buttons (Persian)
        'help' => '📚 راهنما',
        'transactions' => '📋 لیست تراکنش‌ها',
        'balance' => '💰 بدهی ها و طلبکاری ها',
        'report' => '📊 گزارش حساب',
    ],

    'sub_menu' => [
        'transactions_explanation' => 'یکی از گزینه‌های زیر رو انتخاب کن:',
        'report_explanation' => 'یکی از بازه‌های زمانی رو انتخاب کن:',
        'recent_10' => '۱۰ تراکنش اخیر',
        'search' => 'جست‌وجوی تراکنش‌ها',
        'today' => 'گزارش حساب امروز',
        'yesterday' => 'گزارش حساب دیروز',
        'week_to_date' => 'گزارش حساب از اول هفته',
        'month_to_date' => 'گزارش حساب از اول ماه',
        'custom' => 'گزارش دلخواه',
    ],

    /*
    |--------------------------------------------------------------------------
    | Other (neither transaction nor report) fallback
    */

    'other' => [
        'reply' => 'پیامت رو متوجه نشدم. می‌تونی یه خرج، درآمد یا قرض ثبت کنی، یا گزارش بگیری. برای راهنما /help رو بزن.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Processing state (sent immediately on webhook receipt, before AI work)
    */

    'processing' => 'در حال بررسی پیام شما… 🤖',

    /*
    |--------------------------------------------------------------------------
    | Confirmation flow
    */

    'confirmation' => [
        'summary' => '📌 آیا این تراکنش درسته؟',
        'amount_label' => 'مبلغ',
        'type_label' => 'نوع',
        'counterparty' => 'طرف حساب',
        'date_label' => 'تاریخ',
        'due_date_label' => 'سررسید',
        'description' => 'توضیحات',
        'confirm' => '✅ تأیید',
        'edit' => '✏️ ویرایش',
        'cancel' => '✖️ لغو',
        'confirmed' => '✅ ثبت شد.',
        'confirmed_status' => '✅ تأیید شد',
        'cancelled' => '✖️ تراکنش لغو شد.',
        'cancelled_status' => '❌ لغو شد',
        'expired' => '⏰ این درخواست قبلاً منقضی شده. لطفاً دوباره پیام بده.',
        'already_done' => 'این تراکنش قبلاً ثبت شده بود.',
        'edit_prompt' => 'کدوم بخش رو می‌خوای تغییر بدی؟ (مثلاً: مبلغ، طرف حساب، تاریخ یا نوع)',
        'edit_which_field' => 'لطفاً بگو کدوم فیلد: «مبلغ»، «طرف حساب»، «تاریخ» یا «نوع».',
    ],

    /*
    |--------------------------------------------------------------------------
    | Clarifications (ambiguous / missing info)
    */

    'clarify' => [
        'amount' => 'مبلغ رو متوجه نشدم. چند تومن؟',
        'counterparty' => 'به کی / از کی؟ اسم طرف رو بگو.',
        'date' => 'کی بود؟ (مثلاً امروز، دیروز، یا تاریخ دقیق)',
        'due_date' => 'کی پس بده؟ (مثلاً هفته بعد، ماه بعد)',
        'type' => 'این خرج بود، درآمد یا قرض؟',
        'generic_prefix' => 'یه کم دقیق‌تر بگو:',
    ],

    /*
    |--------------------------------------------------------------------------
    | Edit flow (field picker inline keyboard + value questions)
    */

    'edit' => [
        'prompt' => 'کدوم بخش رو می‌خوای تغییر بدی؟',
        'field_amount' => '💰 مبلغ',
        'field_transaction_date' => '📅 تاریخ',
        'field_counterparty' => '👤 طرف حساب',
        'field_transaction_type' => '🔄 نوع',
       'field_description' => '📝 توضیحات',
        'field_category' => '🏷️ دسته‌بندی',
       'ask_amount' => 'مبلغ جدید رو بگو (به تومان).',
        'ask_transaction_date' => 'تاریخ جدید رو بگو (مثلاً امروز، دیروز، یا تاریخ دقیق).',
        'ask_counterparty' => 'طرف حساب جدید رو بگو (به کی / از کی).',
        'ask_transaction_type' => 'نوع جدید رو بگو (خرج، درآمد، قرض دادن، قرض گرفتن، پرداخت بدهی، دریافت طلب یا انتقال).',
       'ask_description' => 'توضیحات جدید رو بگو.',
        'ask_category' => 'دسته‌بندی جدید رو بگو (مثلاً خوراک، حمل و نقل، خرید).',
       'retry' => 'متوجه نشدم. دوباره بگو.',
       'conflict_body' => 'شما داشتی تراکنش دیگه‌ای رو ویرایش می‌کردی، می‌خوای چی کار کنی؟',
       'conflict_continue' => 'باشه ویرایش همون قبلی رو ادامه می‌دم',
       'conflict_abandon' => 'ولش کن بریم برای ویرایش این یکی',
    ],

    /*
    |--------------------------------------------------------------------------
    | Transaction types (Persian labels)
    */

    'types' => [
        'expense' => 'خرج',
        'income' => 'درآمد',
        'loan_given' => 'قرض به دیگری',
        'loan_received' => 'قرض از دیگران',
        'debt_repayment' => 'پرداخت بدهی',
        'receivable_repayment' => 'دریافت طلب',
        'transfer' => 'انتقال',
        'unknown' => 'نامشخص',
    ],

    /*
    |--------------------------------------------------------------------------
    | Errors
    */

    'errors' => [
        'generic' => 'متأسفم، یه مشکلی پیش اومد. لطفاً دوباره تلاش کن.',
        'ai_unavailable' => 'سرویس هوش مصنوعی الان در دسترس نیست. لطفاً کمی بعد دوباره پیام بده.',
        'ai_malformed' => 'پیام رو نتونستم پردازش کنم. میشه واضح‌تر و کوتاه‌تر تکرارش کنی؟',
        'media_unsupported' => 'این نوع فایل پشتیبانی نمی‌شه. لطفاً عکس (JPEG/PNG) یا پیام صوتی بفرست.',
        'media_too_large' => 'حجم فایل زیاده. لطفاً فایل سبک‌تری بفرست.',
        'media_invalid' => 'فایل موردنظر معتبر نیست یا خرابه.',
        'media_audio_disabled' => 'پردازش پیام صوتی فعلاً غیرفعاله. لطفاً متن بفرست.',
        'media_image_disabled' => 'پردازش عکس فعلاً غیرفعاله. لطفاً متن بفرست.',
        'unsupported_message' => 'این نوع پیام رو پشتیبانی نمی‌کنم. متن، صدا یا عکس بفرست.',
        'unresolvable' => 'پیامت رو نتونستم به کاربر متصل کنم. لطفاً دوباره تلاش کن.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Balance summary
    */

    'balance' => [
        'title' => '💰 باقی‌مانده',
        'owed_to_you' => 'طرف این‌ها به تو بدهکارند:',
        'you_owe' => 'تو به این‌ها بدهکارید:',
        'owes' => 'بدهکار: :name — :amount',
        'owed_by' => 'طلبکار: :name — :amount',
        'no_balances' => 'در حال حاضر هیچ بدهی/طلبی ثبت نشده. 🎉',
        'currency' => 'تومان',
    ],

    /*
    |--------------------------------------------------------------------------
    | Unified identity / linking
    */

    'identity' => [
        'already_connected' => 'این حساب قبلاً به کاربر دیگه‌ای متصل شده.',
        'link_generated' => 'کد اتصال شما: :code'."\n".'این کد رو از پلتفرم دیگه (بات تلگرام یا بله) با دستور /link بفرست تا حساب‌هات یکی بشن.'."\n".'کد تا :expires اعتبار داره.',
        'link_consumed' => '✅ حساب‌هات با موفقیت متصل شد.',
        'link_invalid' => 'کد اتصال نامعتبر یا منقضی شده.',
        'link_ask_code' => 'برای اتصال این حساب به پلتفرم دیگه، ابتدا از اون پلتفرم /link رو بزن تا کد بگیری، بعد اینجا /link <code> رو بفرست.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Reporting (Decision 6 / spec: report-generation)
    */

    'reporting' => [
        // Titles — one per report kind.
        'title_list' => '📋 فهرست تراکنش‌ها',
        'title_summary' => '📊 خلاصه مالی',
        'custom_summary' => '📊 گزارش مالی',
        'title_debt_all' => '💰 وضعیت بدهی و طلب',
        'title_debt_one' => '💰 وضعیت :name',

        // Custom summary sections.
        'expenses_section' => '📉 خرج‌ها',
        'income_section' => '📈 درآمدها',
        'percentage_format' => ':percent٪',
        'period_too_long' => '⚠️ بازه زمانی نمی‌تونه بیشتر از یک سال باشه. لطفاً بازه کوتاه‌تری انتخاب کن.',

        // Search / custom report prompts.
        'search_prompt' => '🔍 لطفاً توضیح بده دنبال چه تراکنش‌هایی می‌گردی. مثلاً: «خرج‌های خوراک مرداد» یا «درآمدهای بالای ۱ میلیون».',
        'custom_prompt' => '📅 لطفاً بازه زمانی مورد نظرت رو بگو. مثلاً: «از اول فروردین تا آخر خرداد» یا «سه ماه اخیر».',

        // Fixed-period empty messages.
        'empty_recent_10' => 'هنوز هیچ تراکنشی ثبت نکردی. 🧾',
        'empty_today' => 'امروز هیچ تراکنشی ثبت نشده. ✨',
        'empty_yesterday' => 'دیروز هیچ تراکنشی ثبت نشده.',
        'empty_week' => 'از اول این هفته (شنبه) هیچ تراکنشی ثبت نشده.',
        'empty_month' => 'از اول این ماه هیچ تراکنشی ثبت نشده.',

        // Summary totals.
        'total_expenses' => 'مجموع خرج‌ها: :amount',
        'total_income' => 'مجموع درآمدها: :amount',
        'by_category' => 'به تفکیک دسته:',
        'category_line' => '• :name — خرج: :expense | درآمد: :income',
        'category_line_expense' => '• :name — خرج: :amount',
        'category_line_income' => '• :name — درآمد: :amount',
        'uncategorized' => 'بدون دسته',
        'category_label' => 'دسته',

        // List rows.
        'list_row' => '• :date — :type، :amount ([:category])',
        'list_row_counterparty' => '• :date — :type، :amount ([:category]، طرف: :counterparty)',

        // Debt lines.
        'debt_owes_you' => ':name به شما بدهکار است: :amount',
        'debt_you_owe' => 'شما به :name بدهکارید: :amount',
        'debt_settled' => 'حساب شما با :name تسویه است. ✅',
        'debt_history' => 'تاریخچه:',
        'debt_history_row' => '• :date — :type، :amount',

        // Narrowing hint — only when >20 matches.
        'narrowing_hint' => 'ℹ️ بیش از ۲۰ تراکنش پیدا شد. برای دیدن همه، بازه زمانی یا فیلتر رو دقیق‌تر کن.',

        // Empty / unknown-filter replies — one per ReportEmptyReason.
        'empty_no_matches' => 'تراکنشی با این فیلترها پیدا نشد. فیلترها رو کمی فراخور تغییر بده.',
        'empty_unknown_category' => 'دسته «:name» رو پیدا نکردم. می‌تونی یکی از دسته‌های پیش‌فرض (مثل خوراک، حمل‌ونقل، مسکن) رو امتحان کنی.',
        'empty_unknown_counterparty' => 'هیچ تراکنش یا بدهی با نام «:name» ثبت نشده. اسم طرف رو دقیق‌تر بگو.',
        'empty_no_relationship' => 'در حال حاضر هیچ بدهی یا طلبی ثبت نشده. 🎉',

        // When the report spans all time because no period was requested.
        'all_time_note' => 'ℹ️ چون بازه زمانی مشخص نکردی، کل دوره رو در نظر گرفتم.',
    ],
];
