<?php

namespace App\Service\TestMode;

/**
 * What one simulated application says (AI review simulation, see AiReviewSimulation): answers to the simulation round's
 * questions and the text of its documents (business plan, founder CV, founder bio, financial statements, impact report),
 * all about one made-up business (TestBusiness) so the story holds together.
 *
 * The AI review drops repeated lines and reads the first 4,000 characters of each document (ai_review.max_document_chars),
 * so every line here is different: sentences are drawn without repeating from banks per topic, filled with this business's
 * own numbers, and the tables carry one row per month or year. Plain ASCII and no mbstring (the PHP 8.1 server).
 */
class SimulationContent
{
    /** The questions of a simulation round: text, type, required. Seven are required, so an application answers 7 to 10. */
    public const QUESTIONS = [
        ['Describe your business: what you sell, to whom, and how you make money.', 'long_answer', true],
        ['What problem does your business solve, and how do you know your customers have it?', 'long_answer', true],
        ['Describe your market: its size, your target customers and your main competitors.', 'long_answer', true],
        ['What traction do you have so far? Give numbers (sales, customers, growth).', 'long_answer', true],
        ['How will you use the funding? Break it down by the main costs.', 'long_answer', true],
        ['Tell us about your team and why you are the right people to build this business.', 'long_answer', true],
        ['How many people does the business employ today?', 'number', true],
        ['What social or environmental impact does your business have?', 'long_answer', false],
        ['What are the main risks to your business and how will you manage them?', 'long_answer', false],
        ['Where do you want the business to be in three years?', 'short_answer', false],
    ];

    /** The documents a simulation round asks for. Each application sends four or five of them. */
    public const DOCUMENTS = ['Business plan', 'Founder CV', 'Founder bio', 'Financial statements', 'Impact report'];

    private const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    private const BANKS = [
        'business' => [
            '{b} sells {s} products and services to households, small shops and institutions in {l} and the neighbouring counties.',
            'Our customers order through WhatsApp, phone calls and two agents in {l} market, and almost all of them pay with M-Pesa.',
            'We earn money on every sale at a gross margin of about {m}%, and on a monthly service plan that {p}% of regular customers use.',
            'The business started as a side activity of {f} in {y0} and became a registered company when sales passed {money1} a month.',
            'Most revenue comes from repeat buyers: a typical customer buys {n1} times a month and spends about {money2} each time.',
            'Deliveries are made with two motorbikes and a pickup we hire on busy days, so most orders arrive within {h} hours.',
            'Institutions such as schools, clinics and hotels make up {p2}% of sales and pay on 30-day invoices.',
            'We keep our prices about {p3}% below the large suppliers in Nairobi because we buy directly from producers in {l}.',
            'A small loyalty scheme gives a discount on every tenth order and keeps customers from switching to informal sellers.',
            'Our costs are mainly stock, transport, rent for a store in {l} and the salaries of {t} staff.',
        ],
        'problem' => [
            'Small buyers in {l} pay too much for {s} because supply passes through three or four middlemen before it reaches them.',
            'Before starting, {f} interviewed {n2} shop owners and households; {p}% said late or unreliable supply cost them sales every month.',
            'Producers face the opposite problem: they wait up to {d} days to be paid and sell at whatever price traders offer.',
            'Informal sellers rarely give receipts or credit terms, so institutions that need records struggle to buy from them.',
            'During the {mo} shortage last year prices in {l} rose by {p2}%, and many small businesses closed for weeks.',
            'Customers told us they would pay a little more for reliable delivery, honest weights and the option to pay weekly.',
            'Our pilot with {n3} customers showed that a predictable delivery day cut their stock-outs by more than half.',
            'Waste is a hidden cost: traders lose about {p3}% of perishable stock because storage and transport are poor.',
            'Women traders in particular lack working capital, so they buy in small amounts at the highest unit prices.',
            'We confirmed demand by taking pre-orders for {n4} deliveries before we hired our first driver.',
        ],
        'market' => [
            'About {k1} small businesses and institutions in our target counties buy {s} every month, spending an estimated {money3} a year in total.',
            'Our target customers are small shops, schools, clinics and households earning between KES 20,000 and KES 80,000 a month.',
            'We aim to serve {n5} customers within two years, which is less than {p}% of the market we can reach today.',
            'The two largest competitors are based in Nairobi; they deliver weekly and ask for payment in advance.',
            'Many informal sellers compete on price, but they cannot offer credit, receipts or reliable delivery dates.',
            'County data shows the number of registered small businesses in {l} grew by {p2}% in the last three years.',
            'We reach new customers through chamas, market associations and church groups, which cost far less than advertising.',
            'Our advantage is local: we know the producers, we speak to customers in their language and we deliver within {h} hours.',
            'Neighbouring counties have the same supply gaps, so the model can be repeated with a second store and two more agents.',
            'A survey of {n2} buyers in {mo} found that {p3}% would switch supplier for weekly credit terms.',
        ],
        'traction' => [
            'In the last 12 months {b} sold {r} and the gross margin stayed between {m}% and {m2}%.',
            'We have {c} active customers today, up from {c0} a year ago.',
            'About {p}% of customers buy again every month, and monthly sales grew {g}% in the last quarter.',
            'Our best month was {mo}, with {money1} in sales, helped by a new contract with {n1} schools.',
            'Winning a new customer costs us about {money4}, and an average customer stays for more than {n4} months.',
            'We broke even in month {n1} of operations and have kept positive cash flow for the last {n3} months.',
            'Three institutions signed one-year supply agreements worth {money2} a month together.',
            'Average order value rose from {money4} to {money2} after we added bundles for small shops.',
            'Customer complaints fell by {p2}% once we introduced delivery-day reminders by SMS.',
            'We now handle about {n5} orders a month with the same team that handled half as many a year ago.',
        ],
        'funds' => [
            'We request {q} in total.',
            'About 40% ({q40}) buys a cold-storage unit and shelving, which cuts waste and lets us buy in larger, cheaper batches.',
            'About 35% ({q35}) is working capital for stock, so we can pay producers within seven days and offer customers weekly credit.',
            'About 15% ({q15}) pays for a second delivery motorbike and its first year of insurance and servicing.',
            'The remaining 10% ({q10}) trains our team in bookkeeping, customer service and food-safety standards.',
            'Every shilling is tracked in a separate account and reported to the program every month with receipts.',
            'With this funding we expect sales to reach {money3} a year within 24 months.',
            'The equipment pays for itself in about {n4} months through lower waste and better supplier prices.',
            'We will not use the funding for salaries of the founders or for debt repayment.',
            'If the program funds less than the full amount, we will buy the storage unit first and delay the second motorbike.',
        ],
        'team' => [
            '{f} founded {b} {yy} years ago after working in {s} for more than a decade.',
            'The team of {t} includes a finance lead who closes the accounts every month and an operations lead who plans deliveries.',
            'Our finance lead, {p1n}, is a certified accountant who previously worked for a SACCO in {l}.',
            'Our operations lead, {p2n}, managed a distribution route for a national supplier for six years.',
            'Two advisors meet the founders every month: a retired bank manager and the owner of a logistics company.',
            'More than half of our staff are women and young people from {l}, and every new hire gets two weeks of training.',
            'The founders work full time in the business and own it in equal shares under a signed shareholders agreement.',
            'We hire for honesty and reliability first; drivers and agents are paid a basic salary plus a bonus per delivery.',
            'We have never missed a payroll, including during the {mo} slowdown.',
            'We know our customers personally and most of the team grew up in the communities we serve.',
        ],
        'impact' => [
            'We employ {t} people, and {p}% of them are women or young people under 30.',
            'Our {n5} suppliers are smallholder producers who are now paid within seven days instead of {d}.',
            'Customers save about {money4} a month on average compared with buying from the market middlemen.',
            'Cold storage will reduce the waste of perishable stock by about {p3}%, which also lowers emissions from spoiled goods.',
            'We buy from producers within {h} kilometres of our store, so transport distances stay short.',
            'Every quarter we train suppliers in grading and storage; {n2} producers attended the last session in {mo}.',
            'Four of our staff were unemployed school leavers before joining us; two now lead their own delivery routes.',
            'Institutions that buy from us get receipts and records, which helps them pass their own audits.',
            'We plan to create {n3} new jobs in the next two years, most of them for young people in {l}.',
            'We track impact monthly: jobs, supplier payments, customer savings and waste.',
        ],
        'risk' => [
            'Price changes during dry seasons are our largest risk; we buy ahead in harvest months and keep three weeks of stock.',
            'Late payments by institutions could squeeze cash flow, so we ask for weekly payments from new customers.',
            'Power cuts would damage stored goods once we have cold storage, so the budget includes a backup generator.',
            'A larger competitor could cut prices; our response is better service, credit terms and local relationships.',
            'If a key staff member leaves, written procedures and cross-training let another person take over within a week.',
            'Road conditions in the rainy season slow deliveries; we plan routes a day ahead and warn customers by SMS.',
            'We insure our vehicles and stock, and review every risk with our advisors each quarter.',
            'Fraud risk is managed with M-Pesa-only payments, daily reconciliation and two signatures on payments above {money4}.',
        ],
        'vision' => [
            'In three years we want to serve {n5} customers from two stores and employ {t2} people.',
            'By then we expect annual sales of {money3} and a second branch in a neighbouring county.',
            'We also want to offer producers simple contracts with guaranteed prices at the start of each season.',
        ],
        'cv_profile' => [
            '{f} is the founder and managing director of {b}, based in {l}.',
            'A practical manager with {yy} years of experience in {s}, sales and small-business finance.',
            'Known for building trusted relationships with producers, customers and county officials.',
            'Fluent in English and Kiswahili and comfortable working with community groups and institutions.',
        ],
        'cv_experience' => [
            '{y1} - present: Founder and Managing Director, {b}, {l}. Grew sales from zero to {r} a year.',
            'Leads a team of {t}, negotiates supply contracts and reports to two advisors every month.',
            '{y2} - {y1}: Sales Supervisor, a regional {s} distributor. Managed {n2} retail accounts across three counties.',
            'Opened two new routes and raised the route sales of the team by {p2}% in eighteen months.',
            '{y3} - {y2}: Field Officer, a microfinance institution. Assessed loan applications from small traders.',
            'Trained more than {n3} borrowers in bookkeeping and kept the default rate of the portfolio below five percent.',
        ],
        'cv_education' => [
            'Diploma in Business Management, Kenya Institute of Management.',
            'Certificate in Entrepreneurship and Small Business Finance, a Nairobi business school.',
            'Kenya Certificate of Secondary Education, mean grade B.',
            'Short course in Food Safety and Storage, county agriculture office, {y1}.',
        ],
        'cv_skills' => [
            'Budgeting, cash-flow planning and monthly management accounts.',
            'Supplier negotiation, route planning and stock control.',
            'Customer service and team leadership.',
            'Computer skills: spreadsheets, accounting software and M-Pesa business tools.',
        ],
        'bio' => [
            '{f} grew up in {l}, where the family sold {s} goods from a small stall in the market.',
            'After secondary school {f} worked as a sales assistant and saved enough to study business management.',
            'Years in sales and microfinance showed {f} how much small buyers lose to unreliable supply and high prices.',
            '{f} started {b} with personal savings of {money4} and a borrowed motorbike.',
            'The first customers were neighbours and shop owners from the same market, many of whom still buy every week.',
            'Today {f} leads a team of {t} and spends most mornings with drivers and suppliers before the first deliveries.',
            '{f} mentors young traders through the county youth enterprise office and speaks at market association meetings.',
            '{f} believes reliable supply and fair payment terms can lift many small businesses in {l}.',
            'Outside work {f} chairs a savings group of {n3} members and coaches a youth football team.',
            '{f} wants {b} to become the most trusted {s} supplier in the region within five years.',
        ],
        'finance_notes' => [
            'The accounts are prepared monthly from M-Pesa statements, bank statements and the sales register.',
            'Revenue is recognised when goods are delivered; invoices to institutions are payable within 30 days.',
            'Stock is valued at cost; perishable stock older than seven days is written off.',
            'Vehicles are depreciated over five years and equipment over four years.',
            'The business has no bank loans; a supplier credit line of {money4} is used during harvest months.',
            'Tax returns have been filed on time and the KRA PIN certificate is up to date.',
            'Cash at the end of the year was {cash}, about three months of fixed costs.',
            'The founders draw a fixed monthly salary; profits are kept in the business.',
        ],
    ];

    /** @var array<string, int[]> template indexes already used in the current text, per bank */
    private array $used = [];

    /** @var array<string, string|int> */
    private array $values;

    public function __construct(private TestBusiness $b)
    {
        $year = (int) date('Y');
        $q = max(0, $b->requested);
        $this->values = [
            'b' => $b->name, 'f' => $b->founder, 's' => strtolower($b->sector), 'l' => $b->county, 't' => $b->staff,
            't2' => $b->staff * 2 + random_int(2, 9), 'c' => $b->customers, 'c0' => max(10, (int) round($b->customers * (random_int(40, 75) / 100))),
            'r' => $b->money($b->revenue12), 'q' => $b->money($q), 'q40' => $b->money((int) round($q * 0.40)), 'q35' => $b->money((int) round($q * 0.35)),
            'q15' => $b->money((int) round($q * 0.15)), 'q10' => $b->money($q - (int) round($q * 0.40) - (int) round($q * 0.35) - (int) round($q * 0.15)),
            'm' => random_int(22, 31), 'm2' => random_int(32, 38), 'p' => random_int(55, 85), 'p2' => random_int(12, 35), 'p3' => random_int(8, 25),
            'g' => random_int(6, 22), 'h' => random_int(24, 72), 'd' => random_int(30, 60), 'yy' => $b->years, 'y0' => $year - $b->years,
            'y1' => $year - $b->years, 'y2' => $year - $b->years - random_int(4, 7), 'y3' => $year - $b->years - random_int(8, 12),
            'n1' => random_int(3, 9), 'n2' => random_int(40, 120), 'n3' => random_int(10, 30), 'n4' => random_int(12, 36), 'n5' => random_int(300, 2500),
            'k1' => number_format(random_int(18, 60) * 1000), 'mo' => self::MONTHS[array_rand(self::MONTHS)],
            'money1' => $b->money((int) round($b->monthlySales * (random_int(110, 140) / 100))), 'money2' => $b->money(random_int(3, 40) * 1000),
            'money3' => $b->money($b->revenue12 * random_int(2, 4)), 'money4' => $b->money(random_int(3, 12) * 100),
            'p1n' => $b->personName(), 'p2n' => $b->personName(), 'cash' => $b->money((int) round($b->monthlySales * random_int(15, 30) / 10)),
        ];
    }

    /** An answer to one simulation question (index into QUESTIONS), 500 to 1,500 characters for the long ones. */
    public function answer(int $index): string
    {
        $this->used = [];
        [, $type] = self::QUESTIONS[$index];

        return match ($type) {
            'number' => (string) $this->b->staff,
            'short_answer' => $this->sentences('vision', 2),
            default => $this->sentences(['business', 'problem', 'market', 'traction', 'funds', 'team', 'number', 'impact', 'risk'][$index] ?? 'business', random_int(4, 7)),
        };
    }

    /**
     * The lines of one document (DOCUMENTS), about `$pages` pages of 46 lines. Every line differs from the others.
     *
     * @return string[]
     */
    public function documentLines(string $kind, int $pages): array
    {
        $this->used = [];
        $want = max(1, $pages) * 46;
        $lines = [strtoupper($this->b->name).' - '.strtoupper($kind), "{$this->b->founder} | {$this->b->county}, Kenya | ".date('F Y'), ''];

        $sections = match ($kind) {
            'Founder CV' => [['Profile', 'cv_profile'], ['Experience', 'cv_experience'], ['Education', 'cv_education'], ['Skills', 'cv_skills'], ['Achievements', 'traction'], ['References', null]],
            'Founder bio' => [['About the founder', 'bio'], ['Why this business', 'problem'], ['Leadership and team', 'team'], ['Community work', 'impact']],
            'Financial statements' => [['Basis of preparation', 'finance_notes'], ['Income statement', 'table:income'], ['Monthly sales', 'table:monthly'], ['Balance sheet', 'table:balance'], ['Cash flow', 'table:cash'], ['Notes to the accounts', 'finance_notes'], ['Projections', 'table:projection']],
            'Impact report' => [['Summary', 'impact'], ['Jobs and people', 'team'], ['Suppliers and customers', 'traction'], ['Impact figures', 'table:impact'], ['Risks to impact', 'risk'], ['Next year', 'vision']],
            default => [['Executive summary', 'business'], ['The problem', 'problem'], ['Market', 'market'], ['Traction', 'traction'], ['Team', 'team'], ['Financial summary', 'table:income'], ['Use of funds', 'funds'], ['Risks and mitigation', 'risk'], ['Impact', 'impact'], ['Monthly sales', 'table:monthly'], ['Milestones', 'table:milestones']],
        };

        // First every section once, then more of the sections that still have unused sentences or figures for another year
        for ($round = 0; count($lines) < $want && $round < 4; $round++) {
            foreach ($sections as [$title, $source]) {
                if (count($lines) >= $want) break;
                if ($source === null) {
                    $body = $round === 0 ? ["References are available on request from {$this->b->founder}."] : [];
                } elseif (str_starts_with($source, 'table:')) {
                    // Tables by year repeat with another year's figures; the others appear once
                    $table = substr($source, 6);
                    $body = $round === 0 || in_array($table, ['monthly', 'income', 'cash'], true) ? $this->table($table, $round) : [];
                } else {
                    $body = $this->sentenceList($source, $round === 0 ? 4 : 3);
                }
                if (! $body) continue;
                $lines[] = $round === 0 ? $title : "{$title} (continued, part ".($round + 1).')';
                foreach ($body as $line) $lines[] = $line;
                $lines[] = '';
            }
        }
        // Still short (the banks are used up): monthly figures of earlier years, each row different
        for ($year = (int) date('Y') - 1; count($lines) < $want; $year--) {
            foreach ($this->table('monthly', 0, $year) as $row) $lines[] = $row;
            if ($year < (int) date('Y') - 12) break;
        }

        return array_slice($lines, 0, $want);
    }

    private function sentences(string $bank, int $count): string
    {
        return implode(' ', $this->sentenceList($bank, $count));
    }

    /** @return string[] up to `$count` sentences of the bank, none used before in this text */
    private function sentenceList(string $bank, int $count): array
    {
        $all = self::BANKS[$bank] ?? self::BANKS['business'];
        $free = array_values(array_diff(array_keys($all), $this->used[$bank] ?? []));
        shuffle($free);
        $out = [];
        foreach (array_slice($free, 0, $count) as $i) {
            $this->used[$bank][] = $i;
            $out[] = $this->fill($all[$i]);
        }

        return $out;
    }

    private function fill(string $template): string
    {
        return (string) preg_replace_callback('/\{(\w+)\}/', fn ($m) => (string) ($this->values[$m[1]] ?? $m[0]), $template);
    }

    /** @return string[] rows of a table: every row carries its own figures */
    private function table(string $kind, int $part, ?int $year = null): array
    {
        $b = $this->b;
        $fmt = fn (float $v) => number_format((int) round($v));
        $year ??= (int) date('Y') - $part;

        switch ($kind) {
            case 'monthly':
                $rows = [sprintf('%-12s %14s %10s %14s %12s', "Month {$year}", 'Sales (KES)', 'Orders', 'Costs (KES)', 'Customers')];
                foreach (self::MONTHS as $i => $month) {
                    $sales = $b->monthlySales * (0.72 + $i * 0.025 + random_int(0, 90) / 1000) * (1 - 0.18 * ((int) date('Y') - $year));
                    $rows[] = sprintf('%-12s %14s %10s %14s %12s', $month, $fmt($sales), $fmt($sales / random_int(900, 2600)), $fmt($sales * random_int(64, 78) / 100), $fmt($b->customers * (0.6 + $i * 0.03)));
                }

                return $rows;
            case 'balance':
                $assets = $b->revenue12 * random_int(35, 55) / 100;

                return [
                    sprintf('%-36s %16s %16s', 'Item (KES)', 'This year', 'Last year'),
                    sprintf('%-36s %16s %16s', 'Cash and M-Pesa balances', $fmt($assets * 0.22), $fmt($assets * 0.15)),
                    sprintf('%-36s %16s %16s', 'Stock', $fmt($assets * 0.31), $fmt($assets * 0.26)),
                    sprintf('%-36s %16s %16s', 'Money owed by customers', $fmt($assets * 0.17), $fmt($assets * 0.12)),
                    sprintf('%-36s %16s %16s', 'Vehicles and equipment', $fmt($assets * 0.30), $fmt($assets * 0.33)),
                    sprintf('%-36s %16s %16s', 'Total assets', $fmt($assets), $fmt($assets * 0.86)),
                    sprintf('%-36s %16s %16s', 'Money owed to suppliers', $fmt($assets * 0.14), $fmt($assets * 0.18)),
                    sprintf('%-36s %16s %16s', 'Owners equity', $fmt($assets * 0.86), $fmt($assets * 0.68)),
                ];
            case 'cash':
                $in = $b->revenue12 * 0.94;

                return [
                    sprintf('%-36s %16s', 'Cash flow (KES)', "Year {$year}"),
                    sprintf('%-36s %16s', 'Cash received from customers', $fmt($in)),
                    sprintf('%-36s %16s', 'Paid to suppliers', $fmt(-$in * 0.58)),
                    sprintf('%-36s %16s', 'Salaries paid', $fmt(-$in * 0.17)),
                    sprintf('%-36s %16s', 'Rent, fuel and utilities', $fmt(-$in * 0.09)),
                    sprintf('%-36s %16s', 'Equipment bought', $fmt(-$in * 0.05)),
                    sprintf('%-36s %16s', 'Net change in cash', $fmt($in * 0.11)),
                ];
            case 'projection':
                $rows = [sprintf('%-30s %14s %14s %14s', 'Projection (KES)', 'Year 1', 'Year 2', 'Year 3')];
                foreach (['Revenue' => 1, 'Cost of sales' => 0.66, 'Gross profit' => 0.34, 'Operating costs' => 0.21, 'Net profit' => 0.13, 'Staff' => 0] as $item => $factor) {
                    $rows[] = $item === 'Staff'
                        ? sprintf('%-30s %14s %14s %14s', $item, $b->staff + 2, $b->staff + 5, $b->staff + 9)
                        : sprintf('%-30s %14s %14s %14s', $item, $fmt($b->revenue12 * $factor * 1.3), $fmt($b->revenue12 * $factor * 1.75), $fmt($b->revenue12 * $factor * 2.3));
                }

                return $rows;
            case 'impact':
                return [
                    sprintf('%-44s %12s %12s', 'Indicator', 'Last year', 'This year'),
                    sprintf('%-44s %12s %12s', 'People employed', max(1, $b->staff - random_int(1, 4)), $b->staff),
                    sprintf('%-44s %12s %12s', 'Women and youth employed', max(1, (int) round($b->staff * 0.4)), max(1, (int) round($b->staff * 0.58))),
                    sprintf('%-44s %12s %12s', 'Smallholder suppliers paid', random_int(40, 90), random_int(95, 180)),
                    sprintf('%-44s %12s %12s', 'Average days to pay a supplier', random_int(25, 45), random_int(5, 9)),
                    sprintf('%-44s %12s %12s', 'Customers served', (int) round($b->customers * 0.7), $b->customers),
                    sprintf('%-44s %12s %12s', 'Stock wasted (percent)', random_int(18, 26), random_int(7, 14)),
                    sprintf('%-44s %12s %12s', 'Supplier training sessions held', random_int(1, 3), random_int(4, 8)),
                ];
            case 'milestones':
                $rows = [sprintf('%-10s %-60s', 'Quarter', 'Milestone')];
                $steps = ['Buy and install the cold-storage unit', 'Hire and train two delivery staff', 'Sign supply contracts with five more schools',
                    'Open a collection point in a neighbouring town', 'Launch weekly credit for regular shops', 'Reach break-even on the second route',
                    'Train 50 producers in grading and storage', 'Start monthly impact reporting to funders'];
                foreach ($steps as $i => $step) $rows[] = sprintf('%-10s %-60s', 'Q'.(($i % 4) + 1).' '.((int) date('Y') + intdiv($i, 4) + 1), $step);

                return $rows;
            default: // income
                $rows = [sprintf('%-30s %14s %14s %14s', 'Income statement (KES)', (string) ($year - 2), (string) ($year - 1), (string) $year)];
                foreach (['Revenue' => 1, 'Cost of sales' => 0.64, 'Gross profit' => 0.36, 'Salaries' => 0.15, 'Rent and utilities' => 0.05, 'Transport' => 0.06, 'Marketing' => 0.02, 'Net profit' => 0.08] as $item => $factor) {
                    $rows[] = sprintf('%-30s %14s %14s %14s', $item, $fmt($b->revenue12 * $factor * 0.55), $fmt($b->revenue12 * $factor * 0.78), $fmt($b->revenue12 * $factor));
                }
                $rows[] = "Figures for {$year} are unaudited management accounts prepared by the finance lead.";

                return $rows;
        }
    }
}
