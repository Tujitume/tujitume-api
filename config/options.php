<?php

/*
|--------------------------------------------------------------------------
| Option lists (every dropdown, radio group and chip picker of the app)
|--------------------------------------------------------------------------
| The one source of the app's shared option lists (owner, 2026-12-07: "everything in app uniform ... backend for
| everything"). Served by GET /api/v1/options; the server validates and normalizes with App\Support\Options.
|
| Each option: value (what is stored), en / sw (labels), aliases (older spellings still found in saved data or sent
| by older screens; they are accepted and stored as the value). A value is what the database already holds, so no
| saved row has to change unless an alias is normalized. Optional extras: description (en / sw: the line under an option)
| and meta (facts the screens use: a country's iso / dial code / continent / region, a question type's group, ...).
|
| Not here: screen controls that are never saved (tabs, filters, sort orders, yes / no pickers, theme settings).
*/

$o = fn (string $value, string $en, string $sw, array $aliases = [], array $extra = []) => compact('value', 'en', 'sw', 'aliases') + $extra;

return [

    // Program providers / grant-making organizations (organizations.organization_type). Merged 2026-12-07 from the
    // sign-up list and the Commercial request form; "company" became corporate.
    'organization_types' => [
        $o('foundation', 'Foundation / grantmaker', 'Wakfu / mtoa ruzuku', ['Foundation', 'Corporate Foundation']),
        $o('ngo', 'NGO / nonprofit', 'NGO / shirika lisilo la faida', ['NGO']),
        $o('enterprise_support', 'Enterprise support organization', 'Shirika la kusaidia biashara', ['Social Enterprise']),
        $o('accelerator', 'Accelerator / incubator', 'Kiongeza kasi / kituo cha kulea biashara'),
        $o('government', 'Government / public agency', 'Serikali / shirika la umma', ['Government Agency']),
        $o('corporate', 'Company / corporate (CSR)', 'Kampuni / shirika (CSR)', ['company']),
        $o('financial', 'Financial institution / SACCO', 'Taasisi ya kifedha / SACCO', ['Development Fund']),
        $o('cooperative', 'Cooperative', 'Chama cha ushirika'),
        $o('investor', 'Investment manager', 'Msimamizi wa uwekezaji'),
        $o('international', 'International organization', 'Shirika la kimataifa', ['International Organization']),
        $o('other', 'Other', 'Nyingine'),
    ],

    // Capital organizations (capital_profiles.org_type, watchlists.org_type): English names, as stored
    'capital_org_types' => [
        $o('Angel Network', 'Angel network', 'Mtandao wa wawekezaji binafsi'),
        $o('Venture Capital', 'Venture capital', 'Mtaji wa ubia'),
        $o('Private Equity', 'Private equity', 'Hisa binafsi'),
        $o('Impact Fund', 'Impact fund', 'Mfuko wa athari'),
        $o('Development Finance Institution', 'Development finance institution', 'Taasisi ya fedha za maendeleo', ['Development Finance']),
        $o('Corporate Venture Capital', 'Corporate venture / innovation fund', 'Mfuko wa ubunifu wa kampuni', ['Corporate Venture', 'Corporate Innovation Fund']),
        $o('Bank', 'Bank', 'Benki'),
        $o('Microfinance', 'Microfinance', 'Taasisi ndogo ya fedha'),
        $o('Lender', 'Lender', 'Mkopeshaji'),
        $o('Family Office', 'Family office', 'Ofisi ya familia'),
        $o('Other', 'Other', 'Nyingine'),
    ],

    // Legal structure of a business or organization (organizations / KYC / services / listings)
    'legal_structures' => [
        $o('sole_proprietor', 'Sole proprietor', 'Mmiliki pekee', ['soleProprietor', 'sole_proprietorship']),
        $o('partnership', 'Partnership', 'Ubia'),
        $o('limited_company', 'Limited company', 'Kampuni yenye dhima ndogo', ['limitedCompany', 'private_limited', 'ltd', 'limited', 'company', 'corporate']),
        $o('ngo', 'NGO / nonprofit', 'NGO / shirika lisilo la faida', ['non_profit', 'nonprofit']),
        $o('foundation', 'Foundation', 'Wakfu'),
        $o('cooperative', 'Cooperative', 'Chama cha ushirika'),
        $o('other', 'Other', 'Nyingine'),
    ],

    // users.gender, as stored
    'genders' => [
        $o('Female', 'Female', 'Mwanamke', ['female', 'F', 'f']),
        $o('Male', 'Male', 'Mwanamume', ['male', 'M', 'm']),
        $o('Other', 'Other', 'Nyingine', ['other']),
    ],

    // Business / startup stages. Merged 2026-12-07 from five lists (data/stages, programStages, capital sign-up, ...)
    'business_stages' => [
        $o('idea', 'Idea', 'Wazo', ['Idea']),
        $o('mvp', 'MVP / prototype', 'Mfano wa awali (MVP)', ['MVP']),
        $o('pre_seed', 'Pre-seed', 'Kabla ya mbegu', ['pre-seed', 'Pre-seed']),
        $o('seed', 'Seed', 'Mbegu', ['Seed']),
        $o('early_stage', 'Early stage', 'Hatua ya mwanzo', ['early-stage', 'Early stage']),
        $o('growth', 'Growth', 'Ukuaji', ['Growth']),
        $o('expansion', 'Expansion / scale', 'Upanuzi', ['scale', 'Scale']),
        $o('mature', 'Mature / established', 'Imekomaa', ['established']),
        $o('series_a', 'Series A', 'Awamu A', ['series-a+', 'series_a_plus', 'Series A+']),
        $o('series_b', 'Series B', 'Awamu B'),
        $o('series_c_plus', 'Series C and later', 'Awamu C na kuendelea'),
        $o('pre_ipo', 'Pre-IPO', 'Kabla ya kuorodheshwa sokoni'),
        $o('public', 'Public company', 'Kampuni ya umma'),
    ],

    // Investment ticket and annual turnover ranges (Kenyan shillings)
    'investment_ranges' => [
        $o('0_10k', 'KES 0 – 10,000', 'KES 0 – 10,000', ['KES 0 - 10,000']),
        $o('10k_100k', 'KES 10,000 – 100,000', 'KES 10,000 – 100,000', ['KES 10,000 - 100,000']),
        $o('100k_250k', 'KES 100,000 – 250,000', 'KES 100,000 – 250,000', ['KES 100,000 - 250,000']),
        $o('250k_500k', 'KES 250,000 – 500,000', 'KES 250,000 – 500,000', ['KES 250,000 - 500,000']),
        $o('500k_plus', 'KES 500,000+', 'KES 500,000+', ['KES 500,000+']),
    ],
    'turnover_ranges' => [
        $o('0_10k', 'KES 0 – 10,000', 'KES 0 – 10,000', ['KES 0 - 10,000']),
        $o('10k_100k', 'KES 10,000 – 100,000', 'KES 10,000 – 100,000', ['KES 10,000 - 100,000']),
        $o('100k_250k', 'KES 100,000 – 250,000', 'KES 100,000 – 250,000', ['KES 100,000 - 250,000']),
        $o('250k_500k', 'KES 250,000 – 500,000', 'KES 250,000 – 500,000', ['KES 250,000 - 500,000']),
        $o('500k_plus', 'KES 500,000+', 'KES 500,000+', ['KES 500,000+']),
    ],

    // Social impact areas: codes, as programs and applications store them
    'impact_areas' => [
        $o('food_security', 'Food security', 'Usalama wa chakula', ['Food Security']),
        $o('carbon_reduction', 'Carbon reduction', 'Kupunguza kaboni', ['Carbon Reduction']),
        $o('job_creation', 'Job creation', 'Kubuni nafasi za kazi', ['Job Creation']),
        $o('water_conservation', 'Water conservation', 'Uhifadhi wa maji', ['Water Conservation']),
        $o('education', 'Education', 'Elimu', ['Education']),
        $o('healthcare', 'Healthcare', 'Huduma za afya', ['Healthcare']),
        $o('financial_inclusion', 'Financial inclusion', 'Ujumuishaji wa kifedha', ['Financial Inclusion']),
        $o('gender_equality', 'Gender equality', 'Usawa wa kijinsia', ['Gender Equality']),
        $o('youth_empowerment', 'Youth empowerment', 'Uwezeshaji wa vijana', ['Youth Empowerment']),
        $o('rural_development', 'Rural development', 'Maendeleo ya vijijini', ['Rural Development']),
    ],

    // Business sectors: English names, as stored and matched
    'sectors' => [
        $o('Agriculture', 'Agriculture', 'Kilimo'),
        $o('Arts/Culture', 'Arts / culture', 'Sanaa / utamaduni', ['Creative']),
        $o('Auto', 'Automotive', 'Magari'),
        $o('Domestic (Home Help etc)', 'Domestic services', 'Huduma za nyumbani'),
        $o('Education', 'Education', 'Elimu'),
        $o('Entertainment', 'Entertainment', 'Burudani'),
        $o('Fashion', 'Fashion', 'Mitindo'),
        $o('Finance/Accounting', 'Finance / accounting', 'Fedha / uhasibu', ['Finance']),
        $o('Food', 'Food', 'Chakula'),
        $o('Healthcare', 'Healthcare', 'Huduma za afya', ['Health']),
        $o('Legal', 'Legal', 'Sheria'),
        $o('Media/Internet', 'Media / internet', 'Vyombo vya habari / mtandao'),
        $o('Pets', 'Pets', 'Wanyama vipenzi'),
        $o('Real Estate', 'Real estate', 'Mali isiyohamishika'),
        $o('Renewable Energy', 'Renewable energy', 'Nishati jadidifu'),
        $o('Retail', 'Retail', 'Rejareja'),
        $o('Security', 'Security', 'Usalama'),
        $o('Sports & Gaming', 'Sports & gaming', 'Michezo'),
        $o('Technology/Communications', 'Technology / communications', 'Teknolojia / mawasiliano', ['Technology']),
        $o('Transport', 'Transport', 'Usafiri'),
        $o('Other', 'Other', 'Nyingine'),
    ],


    // Countries (users, businesses, organizations, programs, events store the English name). meta: iso, dial (phone code), continent, region (African countries)
    'countries' => [
        $o('Afghanistan', 'Afghanistan', 'Afghanistan', [], ['meta' => ['iso' => 'af', 'dial' => '93', 'continent' => 'asia']]),
        $o('Albania', 'Albania', 'Albania', [], ['meta' => ['iso' => 'al', 'dial' => '355', 'continent' => 'europe']]),
        $o('Algeria', 'Algeria', 'Algeria', [], ['meta' => ['iso' => 'dz', 'dial' => '213', 'continent' => 'africa', 'region' => 'North Africa']]),
        $o('Andorra', 'Andorra', 'Andorra', [], ['meta' => ['iso' => 'ad', 'dial' => '376', 'continent' => 'europe']]),
        $o('Angola', 'Angola', 'Angola', [], ['meta' => ['iso' => 'ao', 'dial' => '244', 'continent' => 'africa', 'region' => 'Central Africa']]),
        $o('Antigua and Barbuda', 'Antigua and Barbuda', 'Antigua and Barbuda', [], ['meta' => ['iso' => 'ag', 'dial' => '1', 'continent' => 'north_america']]),
        $o('Argentina', 'Argentina', 'Argentina', [], ['meta' => ['iso' => 'ar', 'dial' => '54', 'continent' => 'south_america']]),
        $o('Armenia', 'Armenia', 'Armenia', [], ['meta' => ['iso' => 'am', 'dial' => '374', 'continent' => 'asia']]),
        $o('Australia', 'Australia', 'Australia', [], ['meta' => ['iso' => 'au', 'dial' => '61', 'continent' => 'oceania']]),
        $o('Austria', 'Austria', 'Austria', [], ['meta' => ['iso' => 'at', 'dial' => '43', 'continent' => 'europe']]),
        $o('Azerbaijan', 'Azerbaijan', 'Azerbaijan', [], ['meta' => ['iso' => 'az', 'dial' => '994', 'continent' => 'asia']]),
        $o('Bahamas', 'Bahamas', 'Bahamas', [], ['meta' => ['iso' => 'bs', 'dial' => '1', 'continent' => 'north_america']]),
        $o('Bahrain', 'Bahrain', 'Bahrain', [], ['meta' => ['iso' => 'bh', 'dial' => '973', 'continent' => 'asia']]),
        $o('Bangladesh', 'Bangladesh', 'Bangladesh', [], ['meta' => ['iso' => 'bd', 'dial' => '880', 'continent' => 'asia']]),
        $o('Barbados', 'Barbados', 'Barbados', [], ['meta' => ['iso' => 'bb', 'dial' => '1', 'continent' => 'north_america']]),
        $o('Belarus', 'Belarus', 'Belarus', [], ['meta' => ['iso' => 'by', 'dial' => '375', 'continent' => 'europe']]),
        $o('Belgium', 'Belgium', 'Belgium', [], ['meta' => ['iso' => 'be', 'dial' => '32', 'continent' => 'europe']]),
        $o('Belize', 'Belize', 'Belize', [], ['meta' => ['iso' => 'bz', 'dial' => '501', 'continent' => 'north_america']]),
        $o('Benin', 'Benin', 'Benin', [], ['meta' => ['iso' => 'bj', 'dial' => '229', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('Bhutan', 'Bhutan', 'Bhutan', [], ['meta' => ['iso' => 'bt', 'dial' => '975', 'continent' => 'asia']]),
        $o('Bolivia', 'Bolivia', 'Bolivia', [], ['meta' => ['iso' => 'bo', 'dial' => '591', 'continent' => 'south_america']]),
        $o('Bosnia and Herzegovina', 'Bosnia and Herzegovina', 'Bosnia and Herzegovina', [], ['meta' => ['iso' => 'ba', 'dial' => '387', 'continent' => 'europe']]),
        $o('Botswana', 'Botswana', 'Botswana', [], ['meta' => ['iso' => 'bw', 'dial' => '267', 'continent' => 'africa', 'region' => 'Southern Africa']]),
        $o('Brazil', 'Brazil', 'Brazil', [], ['meta' => ['iso' => 'br', 'dial' => '55', 'continent' => 'south_america']]),
        $o('Brunei', 'Brunei', 'Brunei', [], ['meta' => ['iso' => 'bn', 'dial' => '673', 'continent' => 'asia']]),
        $o('Bulgaria', 'Bulgaria', 'Bulgaria', [], ['meta' => ['iso' => 'bg', 'dial' => '359', 'continent' => 'europe']]),
        $o('Burkina Faso', 'Burkina Faso', 'Burkina Faso', [], ['meta' => ['iso' => 'bf', 'dial' => '226', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('Burundi', 'Burundi', 'Burundi', [], ['meta' => ['iso' => 'bi', 'dial' => '257', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('Cambodia', 'Cambodia', 'Cambodia', [], ['meta' => ['iso' => 'kh', 'dial' => '855', 'continent' => 'asia']]),
        $o('Cameroon', 'Cameroon', 'Cameroon', [], ['meta' => ['iso' => 'cm', 'dial' => '237', 'continent' => 'africa', 'region' => 'Central Africa']]),
        $o('Canada', 'Canada', 'Canada', [], ['meta' => ['iso' => 'ca', 'dial' => '1', 'continent' => 'north_america']]),
        $o('Cape Verde', 'Cape Verde', 'Cape Verde', ['Cabo Verde'], ['meta' => ['iso' => 'cv', 'dial' => '238', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('Central African Republic', 'Central African Republic', 'Central African Republic', [], ['meta' => ['iso' => 'cf', 'dial' => '236', 'continent' => 'africa', 'region' => 'Central Africa']]),
        $o('Chad', 'Chad', 'Chad', [], ['meta' => ['iso' => 'td', 'dial' => '235', 'continent' => 'africa', 'region' => 'Central Africa']]),
        $o('Chile', 'Chile', 'Chile', [], ['meta' => ['iso' => 'cl', 'dial' => '56', 'continent' => 'south_america']]),
        $o('China', 'China', 'China', [], ['meta' => ['iso' => 'cn', 'dial' => '86', 'continent' => 'asia']]),
        $o('Colombia', 'Colombia', 'Colombia', [], ['meta' => ['iso' => 'co', 'dial' => '57', 'continent' => 'south_america']]),
        $o('Comoros', 'Comoros', 'Comoros', [], ['meta' => ['iso' => 'km', 'dial' => '269', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('Congo', 'Congo', 'Congo', [], ['meta' => ['iso' => 'cg', 'dial' => '242', 'continent' => 'africa', 'region' => 'Central Africa']]),
        $o('Congo (DRC)', 'Congo (DRC)', 'Congo (DRC)', ['Democratic Republic of the Congo', 'DRC', 'DR Congo'], ['meta' => ['iso' => 'cd', 'dial' => '243', 'continent' => 'africa', 'region' => 'Central Africa']]),
        $o('Costa Rica', 'Costa Rica', 'Costa Rica', [], ['meta' => ['iso' => 'cr', 'dial' => '506', 'continent' => 'north_america']]),
        $o('Côte d\'Ivoire', 'Côte d\'Ivoire', 'Côte d\'Ivoire', ['Ivory Coast', 'Cote d\'Ivoire'], ['meta' => ['iso' => 'ci', 'dial' => '225', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('Croatia', 'Croatia', 'Croatia', [], ['meta' => ['iso' => 'hr', 'dial' => '385', 'continent' => 'europe']]),
        $o('Cuba', 'Cuba', 'Cuba', [], ['meta' => ['iso' => 'cu', 'dial' => '53', 'continent' => 'north_america']]),
        $o('Cyprus', 'Cyprus', 'Cyprus', [], ['meta' => ['iso' => 'cy', 'dial' => '357', 'continent' => 'asia']]),
        $o('Czech Republic', 'Czech Republic', 'Czech Republic', [], ['meta' => ['iso' => 'cz', 'dial' => '420', 'continent' => 'europe']]),
        $o('Denmark', 'Denmark', 'Denmark', [], ['meta' => ['iso' => 'dk', 'dial' => '45', 'continent' => 'europe']]),
        $o('Djibouti', 'Djibouti', 'Djibouti', [], ['meta' => ['iso' => 'dj', 'dial' => '253', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('Dominica', 'Dominica', 'Dominica', [], ['meta' => ['iso' => 'dm', 'dial' => '1', 'continent' => 'north_america']]),
        $o('Dominican Republic', 'Dominican Republic', 'Dominican Republic', [], ['meta' => ['iso' => 'do', 'dial' => '1', 'continent' => 'north_america']]),
        $o('Ecuador', 'Ecuador', 'Ecuador', [], ['meta' => ['iso' => 'ec', 'dial' => '593', 'continent' => 'south_america']]),
        $o('Egypt', 'Egypt', 'Egypt', [], ['meta' => ['iso' => 'eg', 'dial' => '20', 'continent' => 'africa', 'region' => 'North Africa']]),
        $o('El Salvador', 'El Salvador', 'El Salvador', [], ['meta' => ['iso' => 'sv', 'dial' => '503', 'continent' => 'north_america']]),
        $o('Equatorial Guinea', 'Equatorial Guinea', 'Equatorial Guinea', [], ['meta' => ['iso' => 'gq', 'dial' => '240', 'continent' => 'africa', 'region' => 'Central Africa']]),
        $o('Eritrea', 'Eritrea', 'Eritrea', [], ['meta' => ['iso' => 'er', 'dial' => '291', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('Estonia', 'Estonia', 'Estonia', [], ['meta' => ['iso' => 'ee', 'dial' => '372', 'continent' => 'europe']]),
        $o('Eswatini', 'Eswatini', 'Eswatini', ['Swaziland'], ['meta' => ['iso' => 'sz', 'dial' => '268', 'continent' => 'africa', 'region' => 'Southern Africa']]),
        $o('Ethiopia', 'Ethiopia', 'Ethiopia', [], ['meta' => ['iso' => 'et', 'dial' => '251', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('Fiji', 'Fiji', 'Fiji', [], ['meta' => ['iso' => 'fj', 'dial' => '679', 'continent' => 'oceania']]),
        $o('Finland', 'Finland', 'Finland', [], ['meta' => ['iso' => 'fi', 'dial' => '358', 'continent' => 'europe']]),
        $o('France', 'France', 'France', [], ['meta' => ['iso' => 'fr', 'dial' => '33', 'continent' => 'europe']]),
        $o('Gabon', 'Gabon', 'Gabon', [], ['meta' => ['iso' => 'ga', 'dial' => '241', 'continent' => 'africa', 'region' => 'Central Africa']]),
        $o('Gambia', 'Gambia', 'Gambia', [], ['meta' => ['iso' => 'gm', 'dial' => '220', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('Georgia', 'Georgia', 'Georgia', [], ['meta' => ['iso' => 'ge', 'dial' => '995', 'continent' => 'asia']]),
        $o('Germany', 'Germany', 'Germany', [], ['meta' => ['iso' => 'de', 'dial' => '49', 'continent' => 'europe']]),
        $o('Ghana', 'Ghana', 'Ghana', [], ['meta' => ['iso' => 'gh', 'dial' => '233', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('Greece', 'Greece', 'Greece', [], ['meta' => ['iso' => 'gr', 'dial' => '30', 'continent' => 'europe']]),
        $o('Grenada', 'Grenada', 'Grenada', [], ['meta' => ['iso' => 'gd', 'dial' => '1', 'continent' => 'north_america']]),
        $o('Guatemala', 'Guatemala', 'Guatemala', [], ['meta' => ['iso' => 'gt', 'dial' => '502', 'continent' => 'north_america']]),
        $o('Guinea', 'Guinea', 'Guinea', [], ['meta' => ['iso' => 'gn', 'dial' => '224', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('Guinea-Bissau', 'Guinea-Bissau', 'Guinea-Bissau', [], ['meta' => ['iso' => 'gw', 'dial' => '245', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('Guyana', 'Guyana', 'Guyana', [], ['meta' => ['iso' => 'gy', 'dial' => '592', 'continent' => 'south_america']]),
        $o('Haiti', 'Haiti', 'Haiti', [], ['meta' => ['iso' => 'ht', 'dial' => '509', 'continent' => 'north_america']]),
        $o('Honduras', 'Honduras', 'Honduras', [], ['meta' => ['iso' => 'hn', 'dial' => '504', 'continent' => 'north_america']]),
        $o('Hungary', 'Hungary', 'Hungary', [], ['meta' => ['iso' => 'hu', 'dial' => '36', 'continent' => 'europe']]),
        $o('Iceland', 'Iceland', 'Iceland', [], ['meta' => ['iso' => 'is', 'dial' => '354', 'continent' => 'europe']]),
        $o('India', 'India', 'India', [], ['meta' => ['iso' => 'in', 'dial' => '91', 'continent' => 'asia']]),
        $o('Indonesia', 'Indonesia', 'Indonesia', [], ['meta' => ['iso' => 'id', 'dial' => '62', 'continent' => 'asia']]),
        $o('Iran', 'Iran', 'Iran', [], ['meta' => ['iso' => 'ir', 'dial' => '98', 'continent' => 'asia']]),
        $o('Iraq', 'Iraq', 'Iraq', [], ['meta' => ['iso' => 'iq', 'dial' => '964', 'continent' => 'asia']]),
        $o('Ireland', 'Ireland', 'Ireland', [], ['meta' => ['iso' => 'ie', 'dial' => '353', 'continent' => 'europe']]),
        $o('Israel', 'Israel', 'Israel', [], ['meta' => ['iso' => 'il', 'dial' => '972', 'continent' => 'asia']]),
        $o('Italy', 'Italy', 'Italy', [], ['meta' => ['iso' => 'it', 'dial' => '39', 'continent' => 'europe']]),
        $o('Jamaica', 'Jamaica', 'Jamaica', [], ['meta' => ['iso' => 'jm', 'dial' => '1', 'continent' => 'north_america']]),
        $o('Japan', 'Japan', 'Japan', [], ['meta' => ['iso' => 'jp', 'dial' => '81', 'continent' => 'asia']]),
        $o('Jordan', 'Jordan', 'Jordan', [], ['meta' => ['iso' => 'jo', 'dial' => '962', 'continent' => 'asia']]),
        $o('Kazakhstan', 'Kazakhstan', 'Kazakhstan', [], ['meta' => ['iso' => 'kz', 'dial' => '7', 'continent' => 'asia']]),
        $o('Kenya', 'Kenya', 'Kenya', [], ['meta' => ['iso' => 'ke', 'dial' => '254', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('Kiribati', 'Kiribati', 'Kiribati', [], ['meta' => ['iso' => 'ki', 'dial' => '686', 'continent' => 'oceania']]),
        $o('Kuwait', 'Kuwait', 'Kuwait', [], ['meta' => ['iso' => 'kw', 'dial' => '965', 'continent' => 'asia']]),
        $o('Kyrgyzstan', 'Kyrgyzstan', 'Kyrgyzstan', [], ['meta' => ['iso' => 'kg', 'dial' => '996', 'continent' => 'asia']]),
        $o('Laos', 'Laos', 'Laos', [], ['meta' => ['iso' => 'la', 'dial' => '856', 'continent' => 'asia']]),
        $o('Latvia', 'Latvia', 'Latvia', [], ['meta' => ['iso' => 'lv', 'dial' => '371', 'continent' => 'europe']]),
        $o('Lebanon', 'Lebanon', 'Lebanon', [], ['meta' => ['iso' => 'lb', 'dial' => '961', 'continent' => 'asia']]),
        $o('Lesotho', 'Lesotho', 'Lesotho', [], ['meta' => ['iso' => 'ls', 'dial' => '266', 'continent' => 'africa', 'region' => 'Southern Africa']]),
        $o('Liberia', 'Liberia', 'Liberia', [], ['meta' => ['iso' => 'lr', 'dial' => '231', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('Libya', 'Libya', 'Libya', [], ['meta' => ['iso' => 'ly', 'dial' => '218', 'continent' => 'africa', 'region' => 'North Africa']]),
        $o('Liechtenstein', 'Liechtenstein', 'Liechtenstein', [], ['meta' => ['iso' => 'li', 'dial' => '423', 'continent' => 'europe']]),
        $o('Lithuania', 'Lithuania', 'Lithuania', [], ['meta' => ['iso' => 'lt', 'dial' => '370', 'continent' => 'europe']]),
        $o('Luxembourg', 'Luxembourg', 'Luxembourg', [], ['meta' => ['iso' => 'lu', 'dial' => '352', 'continent' => 'europe']]),
        $o('Madagascar', 'Madagascar', 'Madagascar', [], ['meta' => ['iso' => 'mg', 'dial' => '261', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('Malawi', 'Malawi', 'Malawi', [], ['meta' => ['iso' => 'mw', 'dial' => '265', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('Malaysia', 'Malaysia', 'Malaysia', [], ['meta' => ['iso' => 'my', 'dial' => '60', 'continent' => 'asia']]),
        $o('Maldives', 'Maldives', 'Maldives', [], ['meta' => ['iso' => 'mv', 'dial' => '960', 'continent' => 'asia']]),
        $o('Mali', 'Mali', 'Mali', [], ['meta' => ['iso' => 'ml', 'dial' => '223', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('Malta', 'Malta', 'Malta', [], ['meta' => ['iso' => 'mt', 'dial' => '356', 'continent' => 'europe']]),
        $o('Marshall Islands', 'Marshall Islands', 'Marshall Islands', [], ['meta' => ['iso' => 'mh', 'dial' => '692', 'continent' => 'oceania']]),
        $o('Mauritania', 'Mauritania', 'Mauritania', [], ['meta' => ['iso' => 'mr', 'dial' => '222', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('Mauritius', 'Mauritius', 'Mauritius', [], ['meta' => ['iso' => 'mu', 'dial' => '230', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('Mexico', 'Mexico', 'Mexico', [], ['meta' => ['iso' => 'mx', 'dial' => '52', 'continent' => 'north_america']]),
        $o('Micronesia', 'Micronesia', 'Micronesia', [], ['meta' => ['iso' => 'fm', 'dial' => '691', 'continent' => 'oceania']]),
        $o('Moldova', 'Moldova', 'Moldova', [], ['meta' => ['iso' => 'md', 'dial' => '373', 'continent' => 'europe']]),
        $o('Monaco', 'Monaco', 'Monaco', [], ['meta' => ['iso' => 'mc', 'dial' => '377', 'continent' => 'europe']]),
        $o('Mongolia', 'Mongolia', 'Mongolia', [], ['meta' => ['iso' => 'mn', 'dial' => '976', 'continent' => 'asia']]),
        $o('Montenegro', 'Montenegro', 'Montenegro', [], ['meta' => ['iso' => 'me', 'dial' => '382', 'continent' => 'europe']]),
        $o('Morocco', 'Morocco', 'Morocco', [], ['meta' => ['iso' => 'ma', 'dial' => '212', 'continent' => 'africa', 'region' => 'North Africa']]),
        $o('Mozambique', 'Mozambique', 'Mozambique', [], ['meta' => ['iso' => 'mz', 'dial' => '258', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('Myanmar', 'Myanmar', 'Myanmar', [], ['meta' => ['iso' => 'mm', 'dial' => '95', 'continent' => 'asia']]),
        $o('Namibia', 'Namibia', 'Namibia', [], ['meta' => ['iso' => 'na', 'dial' => '264', 'continent' => 'africa', 'region' => 'Southern Africa']]),
        $o('Nauru', 'Nauru', 'Nauru', [], ['meta' => ['iso' => 'nr', 'dial' => '674', 'continent' => 'oceania']]),
        $o('Nepal', 'Nepal', 'Nepal', [], ['meta' => ['iso' => 'np', 'dial' => '977', 'continent' => 'asia']]),
        $o('Netherlands', 'Netherlands', 'Netherlands', [], ['meta' => ['iso' => 'nl', 'dial' => '31', 'continent' => 'europe']]),
        $o('New Zealand', 'New Zealand', 'New Zealand', [], ['meta' => ['iso' => 'nz', 'dial' => '64', 'continent' => 'oceania']]),
        $o('Nicaragua', 'Nicaragua', 'Nicaragua', [], ['meta' => ['iso' => 'ni', 'dial' => '505', 'continent' => 'north_america']]),
        $o('Niger', 'Niger', 'Niger', [], ['meta' => ['iso' => 'ne', 'dial' => '227', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('Nigeria', 'Nigeria', 'Nigeria', [], ['meta' => ['iso' => 'ng', 'dial' => '234', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('North Korea', 'North Korea', 'North Korea', [], ['meta' => ['iso' => 'kp', 'dial' => '850', 'continent' => 'asia']]),
        $o('North Macedonia', 'North Macedonia', 'North Macedonia', [], ['meta' => ['iso' => 'mk', 'dial' => '389', 'continent' => 'europe']]),
        $o('Norway', 'Norway', 'Norway', [], ['meta' => ['iso' => 'no', 'dial' => '47', 'continent' => 'europe']]),
        $o('Oman', 'Oman', 'Oman', [], ['meta' => ['iso' => 'om', 'dial' => '968', 'continent' => 'asia']]),
        $o('Pakistan', 'Pakistan', 'Pakistan', [], ['meta' => ['iso' => 'pk', 'dial' => '92', 'continent' => 'asia']]),
        $o('Palau', 'Palau', 'Palau', [], ['meta' => ['iso' => 'pw', 'dial' => '680', 'continent' => 'oceania']]),
        $o('Palestine', 'Palestine', 'Palestine', [], ['meta' => ['iso' => 'ps', 'dial' => '970', 'continent' => 'asia']]),
        $o('Panama', 'Panama', 'Panama', [], ['meta' => ['iso' => 'pa', 'dial' => '507', 'continent' => 'north_america']]),
        $o('Papua New Guinea', 'Papua New Guinea', 'Papua New Guinea', [], ['meta' => ['iso' => 'pg', 'dial' => '675', 'continent' => 'oceania']]),
        $o('Paraguay', 'Paraguay', 'Paraguay', [], ['meta' => ['iso' => 'py', 'dial' => '595', 'continent' => 'south_america']]),
        $o('Peru', 'Peru', 'Peru', [], ['meta' => ['iso' => 'pe', 'dial' => '51', 'continent' => 'south_america']]),
        $o('Philippines', 'Philippines', 'Philippines', [], ['meta' => ['iso' => 'ph', 'dial' => '63', 'continent' => 'asia']]),
        $o('Poland', 'Poland', 'Poland', [], ['meta' => ['iso' => 'pl', 'dial' => '48', 'continent' => 'europe']]),
        $o('Portugal', 'Portugal', 'Portugal', [], ['meta' => ['iso' => 'pt', 'dial' => '351', 'continent' => 'europe']]),
        $o('Qatar', 'Qatar', 'Qatar', [], ['meta' => ['iso' => 'qa', 'dial' => '974', 'continent' => 'asia']]),
        $o('Romania', 'Romania', 'Romania', [], ['meta' => ['iso' => 'ro', 'dial' => '40', 'continent' => 'europe']]),
        $o('Russia', 'Russia', 'Russia', [], ['meta' => ['iso' => 'ru', 'dial' => '7', 'continent' => 'europe']]),
        $o('Rwanda', 'Rwanda', 'Rwanda', [], ['meta' => ['iso' => 'rw', 'dial' => '250', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('Saint Kitts and Nevis', 'Saint Kitts and Nevis', 'Saint Kitts and Nevis', [], ['meta' => ['iso' => 'kn', 'dial' => '1', 'continent' => 'north_america']]),
        $o('Saint Lucia', 'Saint Lucia', 'Saint Lucia', [], ['meta' => ['iso' => 'lc', 'dial' => '1', 'continent' => 'north_america']]),
        $o('Saint Vincent and the Grenadines', 'Saint Vincent and the Grenadines', 'Saint Vincent and the Grenadines', [], ['meta' => ['iso' => 'vc', 'dial' => '1', 'continent' => 'north_america']]),
        $o('Samoa', 'Samoa', 'Samoa', [], ['meta' => ['iso' => 'ws', 'dial' => '685', 'continent' => 'oceania']]),
        $o('San Marino', 'San Marino', 'San Marino', [], ['meta' => ['iso' => 'sm', 'dial' => '378', 'continent' => 'europe']]),
        $o('Sao Tome and Principe', 'Sao Tome and Principe', 'Sao Tome and Principe', ['São Tomé and Príncipe'], ['meta' => ['iso' => 'st', 'dial' => '239', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('Saudi Arabia', 'Saudi Arabia', 'Saudi Arabia', [], ['meta' => ['iso' => 'sa', 'dial' => '966', 'continent' => 'asia']]),
        $o('Senegal', 'Senegal', 'Senegal', [], ['meta' => ['iso' => 'sn', 'dial' => '221', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('Serbia', 'Serbia', 'Serbia', [], ['meta' => ['iso' => 'rs', 'dial' => '381', 'continent' => 'europe']]),
        $o('Seychelles', 'Seychelles', 'Seychelles', [], ['meta' => ['iso' => 'sc', 'dial' => '248', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('Sierra Leone', 'Sierra Leone', 'Sierra Leone', [], ['meta' => ['iso' => 'sl', 'dial' => '232', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('Singapore', 'Singapore', 'Singapore', [], ['meta' => ['iso' => 'sg', 'dial' => '65', 'continent' => 'asia']]),
        $o('Slovakia', 'Slovakia', 'Slovakia', [], ['meta' => ['iso' => 'sk', 'dial' => '421', 'continent' => 'europe']]),
        $o('Slovenia', 'Slovenia', 'Slovenia', [], ['meta' => ['iso' => 'si', 'dial' => '386', 'continent' => 'europe']]),
        $o('Solomon Islands', 'Solomon Islands', 'Solomon Islands', [], ['meta' => ['iso' => 'sb', 'dial' => '677', 'continent' => 'oceania']]),
        $o('Somalia', 'Somalia', 'Somalia', [], ['meta' => ['iso' => 'so', 'dial' => '252', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('South Africa', 'South Africa', 'South Africa', [], ['meta' => ['iso' => 'za', 'dial' => '27', 'continent' => 'africa', 'region' => 'Southern Africa']]),
        $o('South Korea', 'South Korea', 'South Korea', [], ['meta' => ['iso' => 'kr', 'dial' => '82', 'continent' => 'asia']]),
        $o('South Sudan', 'South Sudan', 'South Sudan', [], ['meta' => ['iso' => 'ss', 'dial' => '211', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('Spain', 'Spain', 'Spain', [], ['meta' => ['iso' => 'es', 'dial' => '34', 'continent' => 'europe']]),
        $o('Sri Lanka', 'Sri Lanka', 'Sri Lanka', [], ['meta' => ['iso' => 'lk', 'dial' => '94', 'continent' => 'asia']]),
        $o('Sudan', 'Sudan', 'Sudan', [], ['meta' => ['iso' => 'sd', 'dial' => '249', 'continent' => 'africa', 'region' => 'North Africa']]),
        $o('Suriname', 'Suriname', 'Suriname', [], ['meta' => ['iso' => 'sr', 'dial' => '597', 'continent' => 'south_america']]),
        $o('Sweden', 'Sweden', 'Sweden', [], ['meta' => ['iso' => 'se', 'dial' => '46', 'continent' => 'europe']]),
        $o('Switzerland', 'Switzerland', 'Switzerland', [], ['meta' => ['iso' => 'ch', 'dial' => '41', 'continent' => 'europe']]),
        $o('Syria', 'Syria', 'Syria', [], ['meta' => ['iso' => 'sy', 'dial' => '963', 'continent' => 'asia']]),
        $o('Taiwan', 'Taiwan', 'Taiwan', [], ['meta' => ['iso' => 'tw', 'dial' => '886', 'continent' => 'asia']]),
        $o('Tajikistan', 'Tajikistan', 'Tajikistan', [], ['meta' => ['iso' => 'tj', 'dial' => '992', 'continent' => 'asia']]),
        $o('Tanzania', 'Tanzania', 'Tanzania', [], ['meta' => ['iso' => 'tz', 'dial' => '255', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('Thailand', 'Thailand', 'Thailand', [], ['meta' => ['iso' => 'th', 'dial' => '66', 'continent' => 'asia']]),
        $o('Timor-Leste', 'Timor-Leste', 'Timor-Leste', [], ['meta' => ['iso' => 'tl', 'dial' => '670', 'continent' => 'asia']]),
        $o('Togo', 'Togo', 'Togo', [], ['meta' => ['iso' => 'tg', 'dial' => '228', 'continent' => 'africa', 'region' => 'West Africa']]),
        $o('Tonga', 'Tonga', 'Tonga', [], ['meta' => ['iso' => 'to', 'dial' => '676', 'continent' => 'oceania']]),
        $o('Trinidad and Tobago', 'Trinidad and Tobago', 'Trinidad and Tobago', [], ['meta' => ['iso' => 'tt', 'dial' => '1', 'continent' => 'north_america']]),
        $o('Tunisia', 'Tunisia', 'Tunisia', [], ['meta' => ['iso' => 'tn', 'dial' => '216', 'continent' => 'africa', 'region' => 'North Africa']]),
        $o('Turkey', 'Turkey', 'Turkey', [], ['meta' => ['iso' => 'tr', 'dial' => '90', 'continent' => 'asia']]),
        $o('Turkmenistan', 'Turkmenistan', 'Turkmenistan', [], ['meta' => ['iso' => 'tm', 'dial' => '993', 'continent' => 'asia']]),
        $o('Tuvalu', 'Tuvalu', 'Tuvalu', [], ['meta' => ['iso' => 'tv', 'dial' => '688', 'continent' => 'oceania']]),
        $o('Uganda', 'Uganda', 'Uganda', [], ['meta' => ['iso' => 'ug', 'dial' => '256', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('Ukraine', 'Ukraine', 'Ukraine', [], ['meta' => ['iso' => 'ua', 'dial' => '380', 'continent' => 'europe']]),
        $o('United Arab Emirates', 'United Arab Emirates', 'United Arab Emirates', [], ['meta' => ['iso' => 'ae', 'dial' => '971', 'continent' => 'asia']]),
        $o('United Kingdom', 'United Kingdom', 'United Kingdom', ['UK'], ['meta' => ['iso' => 'gb', 'dial' => '44', 'continent' => 'europe']]),
        $o('United States', 'United States', 'United States', ['USA', 'United States of America'], ['meta' => ['iso' => 'us', 'dial' => '1', 'continent' => 'north_america']]),
        $o('Uruguay', 'Uruguay', 'Uruguay', [], ['meta' => ['iso' => 'uy', 'dial' => '598', 'continent' => 'south_america']]),
        $o('Uzbekistan', 'Uzbekistan', 'Uzbekistan', [], ['meta' => ['iso' => 'uz', 'dial' => '998', 'continent' => 'asia']]),
        $o('Vanuatu', 'Vanuatu', 'Vanuatu', [], ['meta' => ['iso' => 'vu', 'dial' => '678', 'continent' => 'oceania']]),
        $o('Vatican City', 'Vatican City', 'Vatican City', [], ['meta' => ['iso' => 'va', 'dial' => '379', 'continent' => 'europe']]),
        $o('Venezuela', 'Venezuela', 'Venezuela', [], ['meta' => ['iso' => 've', 'dial' => '58', 'continent' => 'south_america']]),
        $o('Vietnam', 'Vietnam', 'Vietnam', [], ['meta' => ['iso' => 'vn', 'dial' => '84', 'continent' => 'asia']]),
        $o('Yemen', 'Yemen', 'Yemen', [], ['meta' => ['iso' => 'ye', 'dial' => '967', 'continent' => 'asia']]),
        $o('Zambia', 'Zambia', 'Zambia', [], ['meta' => ['iso' => 'zm', 'dial' => '260', 'continent' => 'africa', 'region' => 'East Africa']]),
        $o('Zimbabwe', 'Zimbabwe', 'Zimbabwe', [], ['meta' => ['iso' => 'zw', 'dial' => '263', 'continent' => 'africa', 'region' => 'East Africa']]),
    ],

    // Regions of Africa used for program targeting and investor preferences
    'african_regions' => [
        $o('East Africa', 'East Africa', 'Afrika Mashariki'),
        $o('West Africa', 'West Africa', 'Afrika Magharibi'),
        $o('Central Africa', 'Central Africa', 'Afrika ya Kati'),
        $o('Southern Africa', 'Southern Africa', 'Kusini mwa Afrika'),
        $o('North Africa', 'North Africa', 'Afrika Kaskazini'),
    ],

    // Continents (program target regions)
    'continents' => [
        $o('africa', 'Africa', 'Afrika'),
        $o('antarctica', 'Antarctica', 'Antaktika'),
        $o('asia', 'Asia', 'Asia'),
        $o('europe', 'Europe', 'Ulaya'),
        $o('north_america', 'North America', 'Amerika Kaskazini'),
        $o('oceania', 'Oceania', 'Oceania'),
        $o('south_america', 'South America', 'Amerika Kusini'),
    ],

    // What a Location question asks for
    'location_parts' => [
        $o('region', 'Target Region', 'Eneo Lengwa'),
        $o('country', 'Country', 'Nchi'),
        $o('specific_location', 'Specific Location', 'Mahali Maalum'),
    ],

    // programs.program_type
    'program_types' => [
        $o('single_round', 'Single Round (Direct Funding)', 'Awamu Moja (Ufadhili wa Moja kwa Moja)', [], ['description' => ['en' => 'One application round with direct approval and funding. Best for straightforward programs.', 'sw' => 'Awamu moja ya maombi yenye idhini na ufadhili wa moja kwa moja. Inafaa zaidi kwa programu zisizo na utata.']]),
        $o('multi_round', 'Multi-Round Competitive Program', 'Programu ya Ushindani ya Awamu Nyingi', [], ['description' => ['en' => 'Multiple evaluation rounds with progressive screening. Ideal for competitive programs, accelerators, and pitch competitions.', 'sw' => 'Awamu nyingi za tathmini zenye uchujaji wa hatua kwa hatua. Inafaa kwa programu za ushindani, viongeza kasi, na mashindano ya mawasilisho ya biashara.'], 'meta' => ['recommended' => true]]),
    ],

    // programs.disbursement_type: how funds reach recipients
    'disbursement_types' => [
        $o('supplier', 'Direct to Supplier', 'Moja kwa Moja kwa Msambazaji', [], ['description' => ['en' => 'Funds paid directly to approved vendors or service providers on behalf of the recipient.', 'sw' => 'Fedha hulipwa moja kwa moja kwa wachuuzi au watoa huduma walioidhinishwa kwa niaba ya mpokeaji.']]),
        $o('beneficiary', 'Direct to Beneficiary', 'Moja kwa Moja kwa Mnufaika', [], ['description' => ['en' => 'Full program amount released directly to the recipient upon approval.', 'sw' => 'Kiasi chote cha programu hutolewa moja kwa moja kwa mpokeaji baada ya kuidhinishwa.']]),
        $o('hybrid', 'Hybrid', 'Mseto', [], ['description' => ['en' => 'A combination of direct-to-supplier and direct-to-beneficiary disbursement.', 'sw' => 'Mchanganyiko wa utoaji wa fedha kwa msambazaji na kwa mnufaika moja kwa moja.']]),
    ],

    // Program bonus considerations (each adds points to the match score)
    'bonus_considerations' => [
        $o('gender_led', 'Gender-Led Business', 'Biashara Inayoongozwa na Wanawake'),
        $o('youth_led', 'Youth-Led Business', 'Biashara Inayoongozwa na Vijana'),
        $o('rural_based', 'Rural-Based Business', 'Biashara ya Vijijini'),
        $o('uses_local_sourcing', 'Local Sourcing', 'Ununuzi wa Ndani'),
    ],

    // Round review method (AI review)
    'review_methods' => [
        $o('manual', 'Manual review', 'Ukaguzi wa mikono', [], ['description' => ['en' => 'Business Coaches assess applications without AI-generated analysis.', 'sw' => 'Wakufunzi wa Biashara hukagua maombi bila uchambuzi wa AI.']]),
        $o('ai_assisted', 'AI-assisted review with human oversight', 'Ukaguzi unaosaidiwa na AI na usimamizi wa binadamu', [], ['description' => ['en' => 'AI compares each scoring criterion with the applicant\'s answers and documents and suggests a score with reasons. Business Coaches check it, score the application and make the final decision.', 'sw' => 'AI hulinganisha kila kigezo cha alama na majibu na nyaraka za mwombaji na kupendekeza alama pamoja na sababu. Wakufunzi wa Biashara huhakiki, hutoa alama na kufanya uamuzi wa mwisho.'], 'meta' => ['recommended' => true]]),
        $o('ai_only', 'AI-only review', 'Ukaguzi wa AI pekee', [], ['description' => ['en' => 'AI compares each scoring criterion with the applicant\'s answers and documents and scores the application without a Business Coach. Opt in only if you are comfortable relying on AI alone.', 'sw' => 'AI hulinganisha kila kigezo cha alama na majibu na nyaraka za mwombaji na kutoa alama bila Mkufunzi wa Biashara. Chagua hii tu ikiwa unaridhika kutegemea AI pekee.']]),
    ],

    // Who reviews a round
    'round_assignment_types' => [
        $o('owner_only', 'Program Owner Only', 'Mmiliki wa Ruzuku Pekee'),
        $o('internal', 'Team Members', 'Wanachama wa Timu'),
        $o('external', 'Business Coaches', 'Wakufunzi wa Biashara'),
        $o('both', 'Team Members and Business Coaches', 'Wanachama wa Timu na Wakufunzi wa Biashara'),
    ],

    // How applications are shared among Business Coaches
    'round_assignment_methods' => [
        $o('manual', 'Manual Assignment', 'Ugawaji wa Mkono', [], ['description' => ['en' => 'You personally choose the business coach or business coaches for each application.', 'sw' => 'Wewe mwenyewe unachagua mkufunzi wa biashara au wakufunzi wa biashara kwa kila ombi.']]),
        $o('round_robin', 'Round Robin', 'Mzunguko wa Raundi', [], ['description' => ['en' => 'The system automatically distributes applications in rotation among business coaches.', 'sw' => 'Mfumo husambaza maombi kiotomatiki kwa zamu miongoni mwa wakufunzi wa biashara.']]),
        $o('load_balanced', 'Load Balanced', 'Usawa wa Mzigo', [], ['description' => ['en' => 'The system automatically assigns applications based on how much work each business coach already has.', 'sw' => 'Mfumo huwapangia maombi kiotomatiki kulingana na kiasi cha kazi ambacho kila mkufunzi wa biashara tayari anacho.']]),
    ],

    // How applicants move to the next round
    'advancement_modes' => [
        $o('manual', 'Manual Selection', 'Uchaguzi wa Mkono'),
        $o('score_threshold', 'Score Threshold', 'Kizingiti cha Alama'),
        $o('fixed_quota', 'Fixed Quota (Top N)', 'Kiasi Kilichowekwa (Juu N)'),
    ],

    // What happens on a tie at the quota
    'tie_rules' => [
        $o('manual', 'Manual Selection', 'Uchaguzi wa Mkono'),
        $o('allow_over_cap', 'Allow Over-Cap for Ties', 'Ruhusu Zaidi ya Kikomo kwa Usawa'),
        $o('secondary_metric', 'Highest Criterion Score', 'Alama ya Kigezo cha Juu Zaidi'),
    ],

    // How a round is scored
    'rubric_modes' => [
        $o('weighted', 'Weighted Criteria', 'Vigezo vya Uzito', [], ['description' => ['en' => 'Recommended', 'sw' => 'Inashauriwa']]),
        $o('simple_total', 'Simple Total', 'Jumla Rahisi', [], ['description' => ['en' => 'e.g., /100', 'sw' => 'k.m., /100']]),
        $o('pass_fail', 'Pass / Fail', 'Pita / Kushindwa', [], ['description' => ['en' => 'Checklist', 'sw' => 'Orodha ya Ukaguzi']]),
    ],

    // Score scale of a round
    'score_ranges' => [
        $o('0-5', '0 – 5', '0 – 5'),
        $o('0-10', '0 – 10', '0 – 10'),
        $o('0-100', '0 – 100', '0 – 100'),
    ],

    // Business Coach kind: team member or outside coach
    'reviewer_types' => [
        $o('internal', 'Team Member', 'Mwanachama wa Timu'),
        $o('external', 'Business Coach', 'Mkufunzi wa Biashara'),
    ],

    // How an outside Business Coach is paid
    'reviewer_fee_bases' => [
        $o('per_application', 'Per application reviewed', 'Kwa kila ombi lililokaguliwa'),
        $o('flat_round_fee', 'Flat round fee', 'Ada moja ya awamu'),
    ],

    // Question / form field types (application questions, M&E checkpoints, step requirements). meta.group: heading in the question sheet; meta.mne: also offered for M&E fields
    'question_types' => [
        $o('short_answer', 'Short Answer', 'Jibu Fupi', ['text'], ['meta' => ['group' => 'Text', 'mne' => true]]),
        $o('long_text', 'Long Answer', 'Jibu Refu', ['long_answer', 'textarea'], ['meta' => ['group' => 'Text', 'mne' => true]]),
        $o('multiple_choice', 'Multiple Choice', 'Chaguo Nyingi', [], ['meta' => ['group' => 'Choice', 'mne' => true]]),
        $o('checkbox', 'Checkboxes', 'Visanduku vya Kuteua', ['checkboxes'], ['meta' => ['group' => 'Choice', 'mne' => true]]),
        $o('dropdown', 'Dropdown', 'Orodha Kunjuzi', [], ['meta' => ['group' => 'Choice', 'mne' => true]]),
        $o('yes_no', 'Yes / No', 'Ndiyo / Hapana', [], ['meta' => ['group' => 'Choice', 'mne' => true]]),
        $o('knockout', 'Knockout (Yes/No)', 'Swali la Kuondoa (Ndiyo/Hapana)', [], ['meta' => ['group' => 'Other', 'mne' => true]]),
        $o('paragraph', 'Paragraph', 'Aya', [], ['meta' => ['group' => 'Text', 'mne' => true]]),
        $o('true_false', 'True/False', 'Kweli/Si Kweli', [], ['meta' => ['group' => 'Choice', 'mne' => true]]),
        $o('rating', 'Rating Scale', 'Kipimo cha Ukadiriaji', ['rating_scale'], ['meta' => ['group' => 'Numbers', 'mne' => true]]),
        $o('linear_scale', 'Linear Scale', 'Kipimo cha Mstari', [], ['meta' => ['group' => 'Numbers', 'mne' => true]]),
        $o('number', 'Number', 'Nambari', [], ['meta' => ['group' => 'Numbers', 'mne' => true]]),
        $o('email', 'Email', 'Barua pepe', [], ['meta' => ['group' => 'Contact', 'mne' => true]]),
        $o('phone', 'Phone Number', 'Nambari ya Simu', [], ['meta' => ['group' => 'Contact', 'mne' => true]]),
        $o('url', 'URL/Website', 'URL/Tovuti', [], ['meta' => ['group' => 'Contact', 'mne' => true]]),
        $o('video_link', 'Video link', 'Kiungo cha video', [], ['meta' => ['group' => 'Contact']]),
        $o('date', 'Date', 'Tarehe', [], ['meta' => ['group' => 'Date and time', 'mne' => true]]),
        $o('time', 'Time', 'Saa', [], ['meta' => ['group' => 'Date and time', 'mne' => true]]),
        $o('datetime', 'Date & Time', 'Tarehe na Saa', [], ['meta' => ['group' => 'Date and time', 'mne' => true]]),
        $o('file_upload', 'File Upload', 'Kupakia Faili', ['file'], ['meta' => ['group' => 'Other', 'mne' => true]]),
        $o('address', 'Address', 'Anwani', [], ['meta' => ['group' => 'Text', 'mne' => true]]),
        $o('location', 'Location', 'Mahali', [], ['meta' => ['group' => 'Other']]),
        $o('currency', 'Currency/Money', 'Sarafu/Pesa', [], ['meta' => ['group' => 'Numbers', 'mne' => true]]),
        $o('percentage', 'Percentage', 'Asilimia', [], ['meta' => ['group' => 'Numbers', 'mne' => true]]),
        $o('matrix', 'Matrix/Grid', 'Jedwali/Gridi', ['matrix_grid'], ['meta' => ['group' => 'Other', 'mne' => true]]),
        $o('ranking', 'Ranking', 'Upangaji wa Nafasi', [], ['meta' => ['group' => 'Choice', 'mne' => true]]),
        $o('signature', 'Signature', 'Sahihi', [], ['meta' => ['group' => 'Other', 'mne' => true]]),
    ],

    // What a File Upload field asks for. photo_video is an older category still found in saved fields (meta.legacy)
    'file_categories' => [
        $o('document', 'Document', 'Hati'),
        $o('photo', 'Photo', 'Picha'),
        $o('video', 'Video', 'Video'),
        $o('beneficiary_list', 'Beneficiary list', 'Orodha ya wanufaika'),
        $o('other', 'Other', 'Nyingine'),
        $o('photo_video', 'Photo/video', 'Picha/video', [], ['meta' => ['legacy' => true]]),
    ],

    // File types a document field accepts
    'document_types' => [
        $o('pdf', 'PDF', 'PDF'),
        $o('doc', 'Word (DOC/DOCX)', 'Word (DOC/DOCX)'),
        $o('excel', 'Excel (XLS/XLSX)', 'Excel (XLS/XLSX)'),
        $o('powerpoint', 'PowerPoint (PPT/PPTX)', 'PowerPoint (PPT/PPTX)'),
        $o('csv', 'CSV', 'CSV'),
        $o('txt', 'Text File (TXT)', 'Faili ya Maandishi (TXT)'),
        $o('rtf', 'Rich Text (RTF)', 'Maandishi Tajiri (RTF)'),
        $o('image', 'Image (JPG/PNG/GIF)', 'Picha (JPG/PNG/GIF)'),
        $o('svg', 'SVG', 'SVG'),
        $o('video', 'Video (MP4/MOV/AVI)', 'Video (MP4/MOV/AVI)'),
        $o('audio', 'Audio (MP3/WAV)', 'Sauti (MP3/WAV)'),
        $o('zip', 'Archive (ZIP/RAR)', 'Kumbukumbu Iliyobanwa (ZIP/RAR)'),
        $o('json', 'JSON', 'JSON'),
        $o('xml', 'XML', 'XML'),
        $o('html', 'HTML', 'HTML'),
        $o('code', 'Code Files', 'Faili za Msimbo'),
        $o('cad', 'CAD Files (DWG/DXF)', 'Faili za CAD (DWG/DXF)'),
        $o('any', 'Any File Type', 'Aina Yoyote ya Faili'),
    ],

    // What a milestone or budget line pays for
    'purpose_types' => [
        $o('capex', 'CAPEX', 'CAPEX', [], ['description' => ['en' => 'Capital Expenditure — physical assets like equipment, machinery, or infrastructure', 'sw' => 'Matumizi ya Mtaji — mali za kudumu kama vifaa, mitambo, au miundombinu']]),
        $o('opex', 'OPEX', 'OPEX', [], ['description' => ['en' => 'Operational Expenditure — day-to-day running costs like salaries, rent, or utilities', 'sw' => 'Matumizi ya Uendeshaji — gharama za kila siku kama mishahara, kodi ya pango, au huduma']]),
        $o('services', 'Services', 'Huduma', [], ['description' => ['en' => 'Professional or technical services such as consulting, training, or outsourced work', 'sw' => 'Huduma za kitaalamu au kiufundi kama ushauri, mafunzo, au kazi zinazotolewa nje']]),
        $o('mixed', 'Mixed', 'Mchanganyiko', [], ['description' => ['en' => 'A combination of capital and operational expenditure within the same milestone', 'sw' => 'Mchanganyiko wa matumizi ya mtaji na ya uendeshaji ndani ya hatua moja']]),
    ],

    // Who may change the milestones of a funding plan
    'planning_modes' => [
        $o('locked', 'Locked - Full Control', 'Imefungwa - Udhibiti Kamili', [], ['description' => ['en' => 'SME cannot edit any milestone details. Grant owner has full control over the funding plan.', 'sw' => 'SME haiwezi kuhariri maelezo yoyote ya hatua. Mmiliki wa ruzuku ana udhibiti kamili wa mpango wa ufadhili.']]),
        $o('hybrid', 'Hybrid - Collaborative', 'Mseto - Ushirikiano', [], ['description' => ['en' => 'SME can edit specific milestone fields. They can suggest changes for your review.', 'sw' => 'SME inaweza kuhariri sehemu maalum za hatua. Inaweza kupendekeza mabadiliko kwa ukaguzi wako.']]),
    ],

    // What an applicant may change in a hybrid funding plan
    'milestone_editable_fields' => [
        $o('title', 'Title', 'Kichwa', [], ['description' => ['en' => 'Can update milestone title', 'sw' => 'Inaweza kusasisha kichwa cha hatua']]),
        $o('description', 'Description', 'Maelezo', [], ['description' => ['en' => 'Can update milestone descriptions and notes', 'sw' => 'Inaweza kusasisha maelezo na kumbukumbu za hatua']]),
        $o('expected_outcomes', 'Expected Outcomes', 'Matokeo Yanayotarajiwa', [], ['description' => ['en' => 'Can define expected outcomes for the milestone', 'sw' => 'Inaweza kufafanua matokeo yanayotarajiwa ya hatua']]),
        $o('document', 'Document', 'Hati', [], ['description' => ['en' => 'Can upload/update milestone documents', 'sw' => 'Inaweza kupakia/kusasisha nyaraka za hatua']]),
        $o('estimated_completion_date', 'Completion Date', 'Tarehe ya Kukamilika', [], ['description' => ['en' => 'Can update estimated completion dates', 'sw' => 'Inaweza kusasisha tarehe zinazokadiriwa za kukamilika']]),
        $o('can_add_suppliers', 'Add Suppliers', 'Ongeza Wasambazaji', [], ['description' => ['en' => 'Can add suppliers to this milestone', 'sw' => 'Inaweza kuongeza wasambazaji kwenye hatua hii']]),
        $o('can_add_budget_items', 'Add Budget Items', 'Ongeza Vipengee vya Bajeti', [], ['description' => ['en' => 'Can add budget items to this milestone', 'sw' => 'Inaweza kuongeza vipengee vya bajeti kwenye hatua hii']]),
    ],

    // How a milestone supplier is paid
    'payment_routes' => [
        $o('direct_to_supplier', 'Direct to Supplier', 'Moja kwa Moja kwa Msambazaji'),
        $o('split', 'Split Payment', 'Malipo Yaliyogawanywa'),
        $o('direct_to_applicant', 'Direct to Applicant', 'Moja kwa Moja kwa Mwombaji'),
    ],

    // A supplier's standing on a milestone
    'supplier_assignment_types' => [
        $o('primary', 'Primary', 'Msingi'),
        $o('approved', 'Approved', 'Imeidhinishwa'),
        $o('preferred', 'Preferred', 'Inayopendelewa'),
    ],

    // Service provider sign-up: kind of supplier
    'supplier_types' => [
        $o('material_goods', 'Material / Goods Supplier', 'Msambazaji wa Vifaa / Bidhaa'),
        $o('business_service', 'Business Service Supplier', 'Msambazaji wa Huduma za Biashara'),
        $o('labor', 'Labor Supplier', 'Msambazaji wa Nguvu Kazi'),
    ],

    // How a supplier / payee receives money
    'payout_methods' => [
        $o('mpesa_lipr', 'Tujitume Wallet Transfer', 'Uhamisho wa Pochi ya Tujitume'),
        $o('mpesa_paybill', 'M-Pesa Paybill', 'M-Pesa Paybill'),
        $o('mpesa_till', 'M-Pesa Till', 'M-Pesa Till'),
        $o('mpesa_mobile', 'M-Pesa Mobile', 'M-Pesa ya Simu'),
        $o('bank_transfer', 'Bank Transfer', 'Uhamisho wa Benki'),
        $o('other', 'Other', 'Nyingine'),
    ],

    // How a payer pays at checkout (Paystack channels). meta.gateway_fee: the gateway's share of the gross payment, used
    // by CheckoutAmountCalculator and shown at checkout; meta.enabled: offered at checkout now (cards: "Coming soon").
    'payment_methods' => [
        $o('mpesa', 'M-Pesa', 'M-Pesa', [], ['meta' => ['gateway_fee' => 0.015, 'enabled' => true]]),
        $o('local_card', 'Local card', 'Kadi ya ndani', [], ['meta' => ['gateway_fee' => 0.029, 'enabled' => false]]),
        $o('intl_card', 'International card', 'Kadi ya kimataifa', [], ['meta' => ['gateway_fee' => 0.038, 'enabled' => false]]),
    ],

    // What a checkout payment is for (the purpose a payment request carries). Aliases: older spellings screens and
    // links still send (grant_* from before programs were renamed, hyphenated route names).
    'payment_purposes' => [
        $o('bids', 'Investment To Business (25% — Initial Payment)', 'Uwekezaji kwa Biashara (25% — Malipo ya Awali)'),
        $o('awaiting_payment', 'Remaining Bid Payment (75% — Final Payment)', 'Malipo ya Zabuni Yaliyobaki (75% — Malipo ya Mwisho)', ['remaining-bid-payment']),
        $o('s_mile', 'Pay Service Fee', 'Lipa Ada ya Huduma', ['service-mile', 'service-milestone']),
        $o('program_milestone', 'Program Milestone Release', 'Kutoa Fedha za Hatua ya Programu', ['program-disbursement', 'program_disbursement', 'program-milestone', 'grant_milestone', 'grant-disbursement', 'grant_disbursement', 'grant-milestone']),
        $o('program_milestone_bulk', 'Bulk Program Milestone Release', 'Kutoa Fedha za Hatua za Programu kwa Pamoja', ['program-milestone-bulk', 'program-bulk-disbursement', 'grant_milestone_bulk', 'grant-milestone-bulk', 'grant-bulk-disbursement']),
        $o('program_disbursement_escrow', 'Fund Program Escrow', 'Weka Fedha za Programu kwenye Escrow', ['program-escrow', 'program_escrow']),
        $o('small_fee', 'Small Fee To Unlock Business', 'Ada Ndogo ya Kufungua Biashara', ['small-fee']),
        $o('capital_milestone', 'Capital Milestone Release', 'Kutoa Fedha za Hatua ya Mtaji', ['capital-disbursement', 'capital-milestone']),
        $o('rmep_remaining_funds', 'RMEP Remaining Funds Release', 'Kutoa Fedha Zilizobaki za RMEP', ['rmep-remaining-funds']),
    ],

    // Evidence a program can ask for in an M&E checkpoint, offered as one-click suggestions. meta.type: the evidence
    // type (mne_evidence_types), meta.field_type: the field that collects it (question_types).
    'mne_evidence_suggestions' => [
        $o('business_registration_certificate', 'Business registration certificate', 'Cheti cha usajili wa biashara', [], ['meta' => ['type' => 'document', 'field_type' => 'file_upload']]),
        $o('purchase_receipts', 'Purchase receipts', 'Risiti za ununuzi', [], ['meta' => ['type' => 'financial', 'field_type' => 'file_upload']]),
        $o('supplier_invoices', 'Supplier invoices', 'Ankara za wasambazaji', [], ['meta' => ['type' => 'financial', 'field_type' => 'file_upload']]),
        $o('inventory_photos', 'Inventory photos', 'Picha za bidhaa zilizopo', [], ['meta' => ['type' => 'photo', 'field_type' => 'file_upload']]),
        $o('site_visit_photos', 'Site visit photos', 'Picha za ziara ya eneo', [], ['meta' => ['type' => 'photo', 'field_type' => 'file_upload']]),
        $o('beneficiary_customer_register', 'Beneficiary/customer register', 'Rejista ya wanufaika/wateja', [], ['meta' => ['type' => 'beneficiary_list', 'field_type' => 'file_upload']]),
        $o('implementation_video', 'Implementation video', 'Video ya utekelezaji', [], ['meta' => ['type' => 'video', 'field_type' => 'file_upload']]),
        $o('website_or_social_media_link', 'Website or social media link', 'Kiungo cha tovuti au mitandao ya kijamii', [], ['meta' => ['type' => 'other', 'field_type' => 'url']]),
    ],

    // Monitoring & evaluation checkpoint types
    'mne_types' => [
        $o('monitoring', 'Check-in', 'Ufuatiliaji'),
        $o('reporting', 'Report review', 'Mapitio ya ripoti'),
        $o('meeting', 'Meeting', 'Mkutano'),
        $o('site_visit', 'Site visit', 'Ziara ya eneo'),
        $o('milestone_review', 'Milestone review', 'Mapitio ya hatua'),
        $o('financial_audit', 'Financial audit', 'Ukaguzi wa fedha'),
        $o('kpi_assessment', 'KPI assessment', 'Tathmini ya KPI'),
        $o('impact_evaluation', 'Impact evaluation', 'Tathmini ya athari'),
        $o('disbursement_approval', 'Disbursement approval', 'Idhini ya malipo'),
        $o('closure_review', 'Closure review', 'Mapitio ya kufunga'),
    ],

    // Who answers an M&E checkpoint
    'checkpoint_respondents' => [
        $o('applicant', 'Applicant', 'Mwombaji'),
        $o('organization', 'Organization', 'Shirika'),
        $o('site_visit_officer', 'Site visit officer', 'Afisa wa ziara ya eneo'),
    ],

    // Kinds of M&E evidence
    'mne_evidence_types' => [
        $o('document', 'Document', 'Hati'),
        $o('photo', 'Photo', 'Picha'),
        $o('video', 'Video', 'Video'),
        $o('financial', 'Financial record', 'Rekodi ya fedha'),
        $o('beneficiary_list', 'Beneficiary list', 'Orodha ya wanufaika'),
        $o('other', 'Other', 'Nyingine'),
    ],

    // Kinds of capital (capital offers and profiles; stored as English names). meta.available: offered to businesses now
    'engagement_types' => [
        $o('Equity', 'Equity', 'Hisa', [], ['meta' => ['available' => true]]),
        $o('Debt', 'Debt', 'Deni'),
        $o('Convertible Note', 'Convertible Note', 'Hati ya Mkopo Inayobadilika'),
        $o('Equipment Financing', 'Equipment Financing', 'Ufadhili wa Vifaa'),
    ],

    // events.event_type (stored as English names)
    'event_types' => [
        $o('Seminar', 'Seminar', 'Semina'),
        $o('Workshop', 'Workshop', 'Warsha'),
        $o('Pitch Day', 'Pitch day', 'Siku ya kuwasilisha mawazo'),
        $o('Networking', 'Networking', 'Kujenga mtandao'),
        $o('Webinar', 'Webinar', 'Semina ya mtandaoni'),
        $o('Conference', 'Conference', 'Kongamano'),
        $o('Other', 'Other', 'Nyingine'),
    ],

    // Service milestone duration units (stored as written)
    'duration_units' => [
        $o('Days', 'Days', 'Siku'),
        $o('Weeks', 'Weeks', 'Wiki'),
        $o('Months', 'Months', 'Miezi'),
    ],

    // Video guides (owner 2026-12-15): who a video is for. Each portal shows its own videos on its Video guides page.
    // Program team = the organization's owner and its team members (they share one portal).
    'video_guide_portals' => [
        $o('program_team', 'Program team', 'Timu ya mpango'),
        $o('entrepreneur', 'Entrepreneurs', 'Wajasiriamali'),
        $o('service_provider', 'Service providers', 'Watoa huduma'),
        $o('business_coach', 'Business Coaches', 'Wakufunzi wa biashara'),
    ],

    // Video guides: the part of the app a video explains (video_guides.topic). meta.portals = the portals whose Video
    // guides page lists it; meta.amari = Amari feature ids (appKnowledge meta.id) whose answer offers "Watch a video".
    // A screen links to its section with ?topic=<value>. Add a section here, then run npm run options:snapshot.
    'video_guide_topics' => [
        // Program team
        $o('program.getting_started', 'Getting started', 'Kuanza', [], ['description' => ['en' => 'A tour of the program portal and what to do first.', 'sw' => 'Ziara ya lango la mpango na cha kufanya kwanza.'], 'meta' => ['portals' => ['program_team'], 'amari' => []]]),
        $o('program.team_member_start', 'Joining as a team member', 'Kujiunga kama mwanatimu', [], ['description' => ['en' => 'Accepting an invitation and what your access level lets you do.', 'sw' => 'Kukubali mwaliko na unachoweza kufanya kwa kiwango chako cha ufikiaji.'], 'meta' => ['portals' => ['program_team'], 'amari' => ['auth.accept-invitation', 'team.accessLevels']]]),
        $o('program.create', 'Create a program', 'Unda mpango', [], ['description' => ['en' => 'Basic information, funding amounts, dates and rounds.', 'sw' => 'Taarifa za msingi, kiasi cha ufadhili, tarehe na awamu.'], 'meta' => ['portals' => ['program_team'], 'amari' => ['programs.create', 'programs.manage']]]),
        $o('program.import', 'Import a program', 'Ingiza mpango', [], ['description' => ['en' => 'Bring a program you already run into Tujitume from your sheets.', 'sw' => 'Leta mpango unaouendesha tayari kwenye Tujitume kutoka kwa majedwali yako.'], 'meta' => ['portals' => ['program_team'], 'amari' => ['programs.import-program', 'programs.import-existing-program', 'programs.import-upload', 'programs.import-sheets', 'programs.import-run']]]),
        $o('program.round_setup', 'Round setup', 'Kuweka awamu', [], ['description' => ['en' => 'Questions, documents, scoring and how applicants move on.', 'sw' => 'Maswali, nyaraka, alama na jinsi waombaji wanavyosonga mbele.'], 'meta' => ['portals' => ['program_team'], 'amari' => ['programs.round-config', 'programs.round-setup', 'programs.round-questions']]]),
        $o('program.applications', 'Review applications', 'Kukagua maombi', [], ['description' => ['en' => 'Reading, scoring and deciding on applications, and finalizing a round.', 'sw' => 'Kusoma, kutoa alama na kuamua maombi, na kukamilisha awamu.'], 'meta' => ['portals' => ['program_team'], 'amari' => ['applications.review', 'applications.detail', 'applications.ai-review', 'applications.finalize-round']]]),
        $o('program.business_coaches', 'Business Coaches', 'Wakufunzi wa biashara', [], ['description' => ['en' => 'Inviting Business Coaches and assigning them reviews.', 'sw' => 'Kualika wakufunzi wa biashara na kuwapa ukaguzi.'], 'meta' => ['portals' => ['program_team'], 'amari' => ['team.reviewers']]]),
        $o('program.team_members', 'Team members and access', 'Wanatimu na ufikiaji', [], ['description' => ['en' => 'Inviting your team and choosing what each person can do.', 'sw' => 'Kualika timu yako na kuchagua kila mtu anachoweza kufanya.'], 'meta' => ['portals' => ['program_team'], 'amari' => ['team.invite', 'team.accessLevels']]]),
        $o('program.funding_setup', 'Funding setup', 'Kuweka ufadhili', [], ['description' => ['en' => 'Milestones, budgets and suppliers for each funded business.', 'sw' => 'Hatua, bajeti na wasambazaji kwa kila biashara iliyofadhiliwa.'], 'meta' => ['portals' => ['program_team'], 'amari' => ['dealroom.funding-setup']]]),
        $o('program.fund_release', 'Agreements and fund release', 'Makubaliano na kutoa fedha', [], ['description' => ['en' => 'The agreement, mid-milestone review, final approval and paying out.', 'sw' => 'Makubaliano, ukaguzi wa katikati, idhini ya mwisho na malipo.'], 'meta' => ['portals' => ['program_team'], 'amari' => ['dealroom.mprv', 'dealroom.mid-milestone', 'dealroom.final-approval', 'dealroom.fund-release']]]),
        $o('program.monitoring', 'Monitoring and evaluation', 'Ufuatiliaji na tathmini', [], ['description' => ['en' => 'Check-ins, reports and evidence after funding.', 'sw' => 'Ufuatiliaji, ripoti na ushahidi baada ya ufadhili.'], 'meta' => ['portals' => ['program_team'], 'amari' => ['dealroom.monitoring']]]),
        $o('program.site_visits', 'Site visits', 'Ziara za eneo', [], ['description' => ['en' => 'Requesting a site visit and reading its report.', 'sw' => 'Kuomba ziara ya eneo na kusoma ripoti yake.'], 'meta' => ['portals' => ['program_team'], 'amari' => ['program-org.site-visit-requests', 'program-work.inspection-requests']]]),
        $o('program.wallet_billing', 'Wallet and billing', 'Pochi na malipo', [], ['description' => ['en' => 'Funding the organization wallet, invoices and your plan.', 'sw' => 'Kuweka pesa kwenye pochi ya shirika, ankara na mpango wako.'], 'meta' => ['portals' => ['program_team'], 'amari' => ['programs.organization-wallet', 'billing.overview']]]),
        $o('program.analytics', 'Analytics', 'Takwimu', [], ['description' => ['en' => 'Reading your program numbers and exporting them.', 'sw' => 'Kusoma takwimu za mpango wako na kuzipakua.'], 'meta' => ['portals' => ['program_team'], 'amari' => ['analytics.program']]]),

        // Entrepreneurs (program side)
        $o('entrepreneur.getting_started', 'Getting started', 'Kuanza', [], ['description' => ['en' => 'A tour of your dashboard and what to do first.', 'sw' => 'Ziara ya dashibodi yako na cha kufanya kwanza.'], 'meta' => ['portals' => ['entrepreneur'], 'amari' => ['entrepreneur.dashboard-home']]]),
        $o('entrepreneur.verify', 'Verify your account', 'Thibitisha akaunti yako', [], ['description' => ['en' => 'The identity check you need before applying.', 'sw' => 'Uthibitisho wa utambulisho unaohitajika kabla ya kuomba.'], 'meta' => ['portals' => ['entrepreneur'], 'amari' => ['account.verify']]]),
        $o('entrepreneur.apply', 'Find and apply to programs', 'Tafuta na uombe mipango', [], ['description' => ['en' => 'Finding a program, filling in the form and following your application.', 'sw' => 'Kutafuta mpango, kujaza fomu na kufuatilia ombi lako.'], 'meta' => ['portals' => ['entrepreneur'], 'amari' => ['programs.apply', 'programs.apply-form', 'programs.my-applications']]]),
        $o('entrepreneur.program_dealroom', 'Your program deal room', 'Chumba chako cha makubaliano', [], ['description' => ['en' => 'Your plan, agreement, milestones and payouts once you are funded.', 'sw' => 'Mpango wako, makubaliano, hatua na malipo baada ya kufadhiliwa.'], 'meta' => ['portals' => ['entrepreneur'], 'amari' => ['programs.dealroom-applicant']]]),
        $o('entrepreneur.services', 'Book services', 'Weka huduma', [], ['description' => ['en' => 'Finding a service, booking it and paying by milestone.', 'sw' => 'Kutafuta huduma, kuiweka na kulipa kwa hatua.'], 'meta' => ['portals' => ['entrepreneur'], 'amari' => ['shared.bookings']]]),

        // Service providers
        $o('service_provider.getting_started', 'Getting started', 'Kuanza', [], ['description' => ['en' => 'A tour of your portal and what to do first.', 'sw' => 'Ziara ya lango lako na cha kufanya kwanza.'], 'meta' => ['portals' => ['service_provider'], 'amari' => ['service-provider.dashboard-home']]]),
        $o('service_provider.services', 'Add and manage services', 'Ongeza na simamia huduma', [], ['description' => ['en' => 'Listing a service, its price and its milestones.', 'sw' => 'Kuorodhesha huduma, bei yake na hatua zake.'], 'meta' => ['portals' => ['service_provider'], 'amari' => ['services.add', 'services.manage', 'services.milestones']]]),
        $o('service_provider.bookings', 'Bookings', 'Uwekaji', [], ['description' => ['en' => 'Accepting bookings, delivering and getting paid.', 'sw' => 'Kukubali uwekaji, kutoa huduma na kulipwa.'], 'meta' => ['portals' => ['service_provider'], 'amari' => ['services.bookings-incoming']]]),
        $o('service_provider.program_work', 'Program work', 'Kazi za mipango', [], ['description' => ['en' => 'Reviews, site visits and orders you do for programs.', 'sw' => 'Ukaguzi, ziara za eneo na oda unazofanya kwa mipango.'], 'meta' => ['portals' => ['service_provider'], 'amari' => ['program-work.service-provider', 'program-work.inspections']]]),
        $o('service_provider.pm_audits', 'Project Manager audits', 'Ukaguzi wa msimamizi wa mradi', [], ['description' => ['en' => 'Audits at each funding stage and how you are paid.', 'sw' => 'Ukaguzi katika kila hatua ya ufadhili na jinsi unavyolipwa.'], 'meta' => ['portals' => ['service_provider'], 'amari' => ['audits.pm']]]),

        // Business Coaches (external, and internal coaches on their coach pages)
        $o('business_coach.getting_started', 'Getting started', 'Kuanza', [], ['description' => ['en' => 'Accepting a request and finding your work.', 'sw' => 'Kukubali ombi na kupata kazi yako.'], 'meta' => ['portals' => ['business_coach'], 'amari' => ['reviewer.programs', 'reviewer.stat-cards']]]),
        $o('business_coach.reviews', 'Review and score applications', 'Kagua na upe maombi alama', [], ['description' => ['en' => 'Reading an application, scoring it and sending your review.', 'sw' => 'Kusoma ombi, kulipa alama na kutuma ukaguzi wako.'], 'meta' => ['portals' => ['business_coach'], 'amari' => ['reviews.applications', 'reviews.scoring']]]),
        $o('business_coach.site_visits', 'Site visits and orders', 'Ziara za eneo na oda', [], ['description' => ['en' => 'Doing a site visit, writing its report and getting paid.', 'sw' => 'Kufanya ziara ya eneo, kuandika ripoti yake na kulipwa.'], 'meta' => ['portals' => ['business_coach'], 'amari' => ['reviewer.site-visits', 'reviewer.site-visits-and-orders']]]),
    ],

    // Time zones (Settings, events, office hours): generated from the server's own list, so a saved zone always validates
    'timezones' => array_map(fn ($zone) => $o($zone, str_replace('_', ' ', $zone), str_replace('_', ' ', $zone)), \DateTimeZone::listIdentifiers()),
];
