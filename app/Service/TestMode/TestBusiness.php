<?php

namespace App\Service\TestMode;

/**
 * One made-up Kenyan business for a generated application: its name, founder, place, sector and numbers, and the text
 * of its documents. Values stay consistent within one application (the plan and the answers tell the same story).
 */
class TestBusiness
{
    private const FIRST = ['Amina', 'Brian', 'Cynthia', 'David', 'Esther', 'Felix', 'Grace', 'Hassan', 'Irene', 'James', 'Kevin', 'Linet', 'Mercy', 'Noah', 'Wanjiru', 'Otieno', 'Fatuma', 'Peter', 'Akinyi', 'Kiprono', 'Nyambura', 'Barasa', 'Halima', 'Mutua'];
    private const LAST = ['Otieno', 'Mwangi', 'Njoroge', 'Kamau', 'Achieng', 'Mohamed', 'Wafula', 'Chebet', 'Kiplagat', 'Odhiambo', 'Naliaka', 'Mutiso', 'Abdi', 'Wekesa', 'Karanja', 'Omondi', 'Wanjala', 'Kariuki'];
    private const COUNTIES = ['Nairobi', 'Mombasa', 'Kisumu', 'Nakuru', 'Eldoret', 'Machakos', 'Nyeri', 'Kakamega', 'Kiambu', 'Meru', 'Kisii', 'Thika', 'Naivasha', 'Embu'];
    private const SECTORS = [
        'Agriculture' => ['Mavuno', 'Shamba', 'Green Valley', 'Harvest Link', 'AgroPlus'],
        'Technology' => ['Tekno', 'Digi', 'Nuru', 'Kazi', 'Pesa'],
        'Healthcare' => ['Afya', 'Uzima', 'CarePoint', 'Tiba', 'MediLink'],
        'Education' => ['Elimu', 'Soma', 'BrightPath', 'Akili', 'LearnHub'],
        'Manufacturing' => ['Jua', 'Imara', 'Fundi', 'Ujenzi', 'CraftWorks'],
        'Energy' => ['SolarNest', 'Nishati', 'Mwangaza', 'PowerUp', 'GreenGrid'],
        'Retail' => ['Duka', 'Soko', 'Biashara', 'MarketLink', 'Rafiki'],
        'Transport & Logistics' => ['Safari', 'Haraka', 'BodaLink', 'Mzigo', 'RouteOne'],
        'Water & Sanitation' => ['Maji', 'Safi', 'AquaPoint', 'Kisima', 'BlueDrop'],
        'Fintech' => ['Akiba', 'Hela', 'Chama', 'MkopoSmart', 'Tuma'],
    ];
    private const SUFFIX = ['Ltd', 'Enterprises', 'Solutions', 'Ventures', 'Cooperative', 'Hub', 'Africa Ltd', 'Group'];
    private const STAGES = ['Idea', 'Pilot', 'Early revenue', 'Growing', 'Scaling'];

    public string $name;
    public string $sector;
    public string $county;
    public string $founder;
    public string $stage;
    public int $years;
    public int $customers;
    public int $staff;
    public int $monthlySales;
    public int $revenue12;
    public int $requested;

    public function __construct(float $maxRequest, private int $paragraphs = 2)
    {
        $this->sector = array_rand(self::SECTORS);
        $prefixes = self::SECTORS[$this->sector];
        $this->name = $prefixes[array_rand($prefixes)].' '.self::SUFFIX[array_rand(self::SUFFIX)];
        $this->county = $this->county();
        $this->founder = $this->personName();
        $this->stage = self::STAGES[array_rand(self::STAGES)];
        $this->years = random_int(1, 9);
        $this->customers = random_int(40, 900);
        $this->staff = random_int(2, 35);
        $this->monthlySales = random_int(60, 900) * 1000;
        $this->revenue12 = $this->monthlySales * random_int(9, 12);
        // What it asks for: within the program's limit per business, in round thousands
        $max = max(0, (int) floor($maxRequest));
        $this->requested = $max < 2000 ? $max : min($max, max(1000, (int) (floor(random_int((int) ($max * 0.4), $max) / 1000) * 1000)));
    }

    public function personName(): string
    {
        return self::FIRST[array_rand(self::FIRST)].' '.self::LAST[array_rand(self::LAST)];
    }

    public function county(): string
    {
        return self::COUNTIES[array_rand(self::COUNTIES)];
    }

    public function slug(): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($this->name)), '-');
    }

    public function money(int $value): string
    {
        return 'KES '.number_format($value);
    }

    public function traction(): string
    {
        return "About {$this->customers} regular customers, {$this->money($this->monthlySales)} in sales a month, growing ".random_int(4, 20).'% a quarter.';
    }

    /** A written answer about `$question`, `$paragraphs` long (the application size decides). */
    public function answer(string $question, bool $short = false): string
    {
        $text = $this->paragraph($this->topic($question));
        if ($short) return substr($text, 0, 160);
        for ($i = 1; $i < $this->paragraphs; $i++) {
            $text .= "\n\n".$this->paragraph(array_rand(self::PARAGRAPHS));
        }

        return $text;
    }

    /**
     * About `$count` lines of a document of this kind (pitch deck, business plan, financial statement, CV,
     * registration certificate, or any other required document), as sections of real-looking content.
     *
     * @return string[]
     */
    public function documentLines(string $kind, int $count): array
    {
        $title = ucwords(trim($kind) !== '' ? $kind : 'Supporting document');
        $lines = [strtoupper($this->name).' - '.$title, "Prepared by {$this->founder}, Founder | {$this->county}, Kenya | ".date('F Y'), ''];
        $sections = preg_match('/cv|resume|curriculum/i', $kind)
            ? ['Profile', 'Experience', 'Education', 'Skills', 'References']
            : (preg_match('/financ|statement|account|budget/i', $kind)
                ? ['Summary', 'Income statement', 'Balance sheet', 'Cash flow', 'Notes to the accounts', 'Projections']
                : ['Executive summary', 'Problem', 'Solution', 'Market', 'Business model', 'Traction', 'Team', 'Financials', 'Use of funds', 'Risks and mitigation', 'Impact', 'Milestones']);
        $i = 0;
        while (count($lines) < $count) {
            $section = $sections[$i % count($sections)];
            $lines[] = ($i >= count($sections) ? 'Annex: ' : '').$section;
            $lines[] = str_repeat('-', strlen($section) + ($i >= count($sections) ? 7 : 0));
            if (preg_match('/financ|income|balance|cash|projection|use of funds/i', $section)) {
                foreach ($this->table($section) as $row) $lines[] = $row;
            } else {
                $lines[] = $this->paragraph($this->topic($section));
                $lines[] = $this->paragraph(array_rand(self::PARAGRAPHS));
            }
            $lines[] = '';
            $i++;
        }

        return array_slice($lines, 0, $count);
    }

    /** @return string[] */
    private function table(string $section): array
    {
        $rows = [sprintf('%-34s %16s %16s %16s', 'Item', 'Year 1', 'Year 2', 'Year 3')];
        $base = $this->revenue12;
        foreach (['Revenue', 'Cost of sales', 'Gross profit', 'Salaries', 'Rent and utilities', 'Marketing', 'Transport', 'Net profit'] as $k => $item) {
            $factor = [1, 0.55, 0.45, 0.18, 0.06, 0.04, 0.05, 0.12][$k];
            $values = array_map(fn ($y) => number_format((int) ($base * $factor * (1 + 0.35 * $y))), [0, 1, 2]);
            $rows[] = sprintf('%-34s %16s %16s %16s', $item, ...$values);
        }
        $rows[] = '';
        $rows[] = "{$section}: figures in KES. Requested funding of {$this->money($this->requested)} is spent on stock (40%), equipment (35%) and staff training (25%).";

        return $rows;
    }

    private const PARAGRAPHS = [
        'team' => '{f} founded {b} {y} years ago after working in {s} for a decade. The team of {t} includes a finance lead who keeps monthly accounts and an operations lead who manages {c} customer relationships. We meet our two advisors every month and report to them on sales, costs and hiring.',
        'product' => '{b} offers {s} products and services to households and small businesses in {l} and nearby counties. Customers order by phone or WhatsApp and pay with M-Pesa; we deliver within 48 hours. The next version adds a simple ordering app and credit terms for regular buyers.',
        'problem' => 'Small {s} businesses in {l} lose up to 30% of their income to waste, slow payments and poor access to suppliers. We saw this first-hand and interviewed more than 60 owners before building anything. They want reliable supply, fair prices and payment flexibility.',
        'market' => 'There are about 40,000 small businesses in our target counties and the average customer spends KES 3,500 a month on {s}. We aim at 2,000 customers within two years, under 5% of the market, and we can reach them through existing chamas and market associations.',
        'competition' => 'Our competitors are two larger firms in Nairobi and many informal sellers. We are 15% cheaper than the large firms, faster than informal sellers, and we offer credit to regular customers. Our local relationships and delivery network are hard to copy.',
        'traction' => 'In the last 12 months {b} sold {r} with a 28% gross margin. We have {c} active customers, 70% of them buy again every month, and sales grew 18% in the last quarter. Winning a new customer costs us about KES 400.',
        'finance' => 'Revenue for the last 12 months was {r}. Costs are mostly stock, transport and {t} salaries. We broke even in month seven and keep three months of costs in reserve. We request {q} to buy equipment and stock and to train our team.',
        'legal' => '{b} is registered with the Business Registration Service and holds a county business permit and a KRA PIN. The founders own the company in equal shares under a signed shareholders agreement, and we file our tax returns on time.',
        'impact' => 'We employ {t} people, more than half of them women and young people from {l}. Every new customer saves about KES 1,200 a month, and our suppliers are 150 smallholder producers who get paid within seven days.',
        'risk' => 'Our main risks are price changes, late customer payments and power cuts. We buy stock in advance during the harvest, ask regular customers for weekly payments, and run a backup generator. We review these risks with our advisors every quarter.',
    ];

    private function topic(string $text): string
    {
        $map = [
            'team' => '/team|founder|experience|background|commitment|qualif|cv|profile|staff/i', 'product' => '/product|service|solution|offer|demo|business model/i',
            'problem' => '/problem|need|pain|challenge/i', 'market' => '/market|customer|segment|size|opportunit/i', 'competition' => '/compet|advantage|differen/i',
            'traction' => '/traction|sales|growth|acquisition|users|milestone/i', 'finance' => '/financ|revenue|profit|cost|funding|budget|margin|use of funds/i',
            'legal' => '/legal|equity|registr|ownership|incorporat|shareholder|licen|complian/i', 'impact' => '/impact|social|women|youth|job|community|environment/i',
            'risk' => '/risk|mitigat|threat/i',
        ];
        foreach ($map as $topic => $pattern) if (preg_match($pattern, $text)) return $topic;

        return array_rand(self::PARAGRAPHS);
    }

    private function paragraph(string $topic): string
    {
        return strtr(self::PARAGRAPHS[$topic] ?? self::PARAGRAPHS['product'], [
            '{f}' => $this->founder, '{b}' => $this->name, '{y}' => (string) $this->years, '{s}' => strtolower($this->sector),
            '{t}' => (string) $this->staff, '{c}' => (string) $this->customers, '{l}' => $this->county, '{r}' => $this->money($this->revenue12),
            '{q}' => $this->money($this->requested),
        ]);
    }
}
