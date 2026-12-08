<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craftcommercetests\unit\models;

use Codeception\Test\Unit;
use craft\commerce\models\StoreSettings;
use yii\base\InvalidConfigException;

/**
 * StoreTest
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.0
 */
class StoreTest extends Unit
{
    /**
     * @param bool $expectException
     * @param array $expected
     * @return void
     * @dataProvider setCountriesDataProvider
     */
    public function testSetCountries(mixed $countries, bool $expectException, array $expected): void
    {
        $store = new StoreSettings();
        if ($expectException) {
            $this->expectException(InvalidConfigException::class);
        }

        $store->setCountries($countries);

        self::assertEquals($expected, $store->getCountries());
    }

    /**
     * @param array $countries
     * @param array $expected
     * @return void
     * @throws InvalidConfigException
     * @dataProvider getCountriesDataProvider
     */
    public function testGetCountriesList(array $countries, array $expected): void
    {
        $store = new StoreSettings();
        $store->setCountries($countries);

        self::assertEquals($expected, $store->getCountriesList());
    }

    /**
     * @param array $countries
     * @param array $expected
     * @return void
     * @throws InvalidConfigException
     * @dataProvider getAdministrativeAreasListByCountryCodeDataProvider
     */
    public function testGetAdministrativeAreasListByCountryCode(array $countries, array $expected): void
    {
        $store = new StoreSettings();
        $store->setCountries($countries);

        self::assertEquals($expected, $store->getAdministrativeAreasListByCountryCode());
    }

    /**
     * @return array
     */
    public function getAdministrativeAreasListByCountryCodeDataProvider(): array
    {
        return [
            [['US', 'GB'], [
                'US' => [
                    'AL' => 'Alabama',
                    'AK' => 'Alaska',
                    'AS' => 'American Samoa',
                    'AZ' => 'Arizona',
                    'AR' => 'Arkansas',
                    'AA' => 'Armed Forces (AA)',
                    'AE' => 'Armed Forces (AE)',
                    'AP' => 'Armed Forces (AP)',
                    'CA' => 'California',
                    'CO' => 'Colorado',
                    'CT' => 'Connecticut',
                    'DE' => 'Delaware',
                    'DC' => 'District of Columbia',
                    'FL' => 'Florida',
                    'GA' => 'Georgia',
                    'GU' => 'Guam',
                    'HI' => 'Hawaii',
                    'ID' => 'Idaho',
                    'IL' => 'Illinois',
                    'IN' => 'Indiana',
                    'IA' => 'Iowa',
                    'KS' => 'Kansas',
                    'KY' => 'Kentucky',
                    'LA' => 'Louisiana',
                    'ME' => 'Maine',
                    'MH' => 'Marshall Islands',
                    'MD' => 'Maryland',
                    'MA' => 'Massachusetts',
                    'MI' => 'Michigan',
                    'FM' => 'Micronesia',
                    'MN' => 'Minnesota',
                    'MS' => 'Mississippi',
                    'MO' => 'Missouri',
                    'MT' => 'Montana',
                    'NE' => 'Nebraska',
                    'NV' => 'Nevada',
                    'NH' => 'New Hampshire',
                    'NJ' => 'New Jersey',
                    'NM' => 'New Mexico',
                    'NY' => 'New York',
                    'NC' => 'North Carolina',
                    'ND' => 'North Dakota',
                    'MP' => 'Northern Mariana Islands',
                    'OH' => 'Ohio',
                    'OK' => 'Oklahoma',
                    'OR' => 'Oregon',
                    'PW' => 'Palau',
                    'PA' => 'Pennsylvania',
                    'PR' => 'Puerto Rico',
                    'RI' => 'Rhode Island',
                    'SC' => 'South Carolina',
                    'SD' => 'South Dakota',
                    'TN' => 'Tennessee',
                    'TX' => 'Texas',
                    'UT' => 'Utah',
                    'VT' => 'Vermont',
                    'VI' => 'Virgin Islands',
                    'VA' => 'Virginia',
                    'WA' => 'Washington',
                    'WV' => 'West Virginia',
                    'WI' => 'Wisconsin',
                    'WY' => 'Wyoming',
                ],
                'GB' => [
                    'ABE' => 'Aberdeen City',
                    'ABD' => 'Aberdeenshire',
                    'ANS' => 'Angus',
                    'ANN' => 'Antrim and Newtownabbey',
                    'AND' => 'Ards and North Down',
                    'AGB' => 'Argyll and Bute',
                    'ABC' => 'Armagh City, Banbridge and Craigavon',
                    'BDG' => 'Barking and Dagenham',
                    'BNE' => 'Barnet',
                    'BNS' => 'Barnsley',
                    'BAS' => 'Bath and North East Somerset',
                    'BDF' => 'Bedford',
                    'BFS' => 'Belfast City',
                    'BEX' => 'Bexley',
                    'BIR' => 'Birmingham',
                    'BBD' => 'Blackburn with Darwen',
                    'BPL' => 'Blackpool',
                    'BGW' => 'Blaenau Gwent',
                    'BOL' => 'Bolton',
                    'BCP' => 'Bournemouth, Christchurch and Poole',
                    'BRC' => 'Bracknell Forest',
                    'BRD' => 'Bradford',
                    'BEN' => 'Brent',
                    'BGE' => 'Bridgend',
                    'BNH' => 'Brighton and Hove',
                    'BRY' => 'Bromley',
                    'BKM' => 'Buckinghamshire',
                    'BUR' => 'Bury',
                    'CAY' => 'Caerphilly',
                    'CLD' => 'Calderdale',
                    'CAM' => 'Cambridgeshire',
                    'CMD' => 'Camden',
                    'CRF' => 'Cardiff',
                    'CMN' => 'Carmarthenshire',
                    'CCG' => 'Causeway Coast and Glens',
                    'CBF' => 'Central Bedfordshire',
                    'CGN' => 'Ceredigion',
                    'CHE' => 'Cheshire East',
                    'CHW' => 'Cheshire West and Chester',
                    'BST' => 'City of Bristol',
                    'EDH' => 'City of Edinburgh',
                    'LND' => 'City of London',
                    'CLK' => 'Clackmannanshire',
                    'CWY' => 'Conwy',
                    'CON' => 'Cornwall',
                    'DUR' => 'County Durham',
                    'COV' => 'Coventry',
                    'CRY' => 'Croydon',
                    'CMA' => 'Cumbria',
                    'DAL' => 'Darlington',
                    'DEN' => 'Denbighshire',
                    'DER' => 'Derby',
                    'DBY' => 'Derbyshire',
                    'DRS' => 'Derry and Strabane',
                    'DEV' => 'Devon',
                    'DNC' => 'Doncaster',
                    'DOR' => 'Dorset',
                    'DUD' => 'Dudley',
                    'DGY' => 'Dumfries and Galloway',
                    'DND' => 'Dundee City',
                    'EAL' => 'Ealing',
                    'EAY' => 'East Ayrshire',
                    'EDU' => 'East Dunbartonshire',
                    'ELN' => 'East Lothian',
                    'ERW' => 'East Renfrewshire',
                    'ERY' => 'East Riding of Yorkshire',
                    'ESX' => 'East Sussex',
                    'ELS' => 'Eilean Siar',
                    'ENF' => 'Enfield',
                    'ESS' => 'Essex',
                    'FAL' => 'Falkirk',
                    'FMO' => 'Fermanagh and Omagh',
                    'FIF' => 'Fife',
                    'FLN' => 'Flintshire',
                    'GAT' => 'Gateshead',
                    'GLG' => 'Glasgow City',
                    'GLS' => 'Gloucestershire',
                    'GRE' => 'Greenwich',
                    'GWN' => 'Gwynedd',
                    'HCK' => 'Hackney',
                    'HAL' => 'Halton',
                    'HMF' => 'Hammersmith and Fulham',
                    'HAM' => 'Hampshire',
                    'HRY' => 'Haringey',
                    'HRW' => 'Harrow',
                    'HPL' => 'Hartlepool',
                    'HAV' => 'Havering',
                    'HEF' => 'Herefordshire',
                    'HRT' => 'Hertfordshire',
                    'HLD' => 'Highland',
                    'HIL' => 'Hillingdon',
                    'HNS' => 'Hounslow',
                    'IVC' => 'Inverclyde',
                    'AGY' => 'Isle of Anglesey',
                    'IOW' => 'Isle of Wight',
                    'IOS' => 'Isles of Scilly',
                    'ISL' => 'Islington',
                    'KEC' => 'Kensington and Chelsea',
                    'KEN' => 'Kent',
                    'KHL' => 'Kingston upon Hull',
                    'KTT' => 'Kingston upon Thames',
                    'KIR' => 'Kirklees',
                    'KWL' => 'Knowsley',
                    'LBH' => 'Lambeth',
                    'LAN' => 'Lancashire',
                    'LDS' => 'Leeds',
                    'LCE' => 'Leicester',
                    'LEC' => 'Leicestershire',
                    'LEW' => 'Lewisham',
                    'LIN' => 'Lincolnshire',
                    'LBC' => 'Lisburn and Castlereagh',
                    'LIV' => 'Liverpool',
                    'LUT' => 'Luton',
                    'MAN' => 'Manchester',
                    'MDW' => 'Medway',
                    'MTY' => 'Merthyr Tydfil',
                    'MRT' => 'Merton',
                    'MEA' => 'Mid and East Antrim',
                    'MUL' => 'Mid-Ulster',
                    'MDB' => 'Middlesbrough',
                    'MLN' => 'Midlothian',
                    'MIK' => 'Milton Keynes',
                    'MON' => 'Monmouthshire',
                    'MRY' => 'Moray',
                    'NTL' => 'Neath Port Talbot',
                    'NET' => 'Newcastle upon Tyne',
                    'NWM' => 'Newham',
                    'NWP' => 'Newport',
                    'NMD' => 'Newry, Mourne and Down',
                    'NFK' => 'Norfolk',
                    'NAY' => 'North Ayrshire',
                    'NEL' => 'North East Lincolnshire',
                    'NLK' => 'North Lanarkshire',
                    'NLN' => 'North Lincolnshire',
                    'NNH' => 'North Northamptonshire',
                    'NSM' => 'North Somerset',
                    'NTY' => 'North Tyneside',
                    'NYK' => 'North Yorkshire',
                    'NBL' => 'Northumberland',
                    'NGM' => 'Nottingham',
                    'NTT' => 'Nottinghamshire',
                    'OLD' => 'Oldham',
                    'ORK' => 'Orkney Islands',
                    'OXF' => 'Oxfordshire',
                    'PEM' => 'Pembrokeshire',
                    'PKN' => 'Perth and Kinross',
                    'PTE' => 'Peterborough',
                    'PLY' => 'Plymouth',
                    'POR' => 'Portsmouth',
                    'POW' => 'Powys',
                    'RDG' => 'Reading',
                    'RDB' => 'Redbridge',
                    'RCC' => 'Redcar and Cleveland',
                    'RFW' => 'Renfrewshire',
                    'RCT' => 'Rhondda Cynon Taff',
                    'RIC' => 'Richmond upon Thames',
                    'RCH' => 'Rochdale',
                    'ROT' => 'Rotherham',
                    'RUT' => 'Rutland',
                    'SLF' => 'Salford',
                    'SAW' => 'Sandwell',
                    'SCB' => 'Scottish Borders',
                    'SFT' => 'Sefton',
                    'SHF' => 'Sheffield',
                    'ZET' => 'Shetland Islands',
                    'SHR' => 'Shropshire',
                    'SLG' => 'Slough',
                    'SOL' => 'Solihull',
                    'SOM' => 'Somerset',
                    'SAY' => 'South Ayrshire',
                    'SGC' => 'South Gloucestershire',
                    'SLK' => 'South Lanarkshire',
                    'STY' => 'South Tyneside',
                    'STH' => 'Southampton',
                    'SOS' => 'Southend-on-Sea',
                    'SWK' => 'Southwark',
                    'SHN' => 'St. Helens',
                    'STS' => 'Staffordshire',
                    'STG' => 'Stirling',
                    'SKP' => 'Stockport',
                    'STT' => 'Stockton-on-Tees',
                    'STE' => 'Stoke-on-Trent',
                    'SFK' => 'Suffolk',
                    'SND' => 'Sunderland',
                    'SRY' => 'Surrey',
                    'STN' => 'Sutton',
                    'SWA' => 'Swansea',
                    'SWD' => 'Swindon',
                    'TAM' => 'Tameside',
                    'TFW' => 'Telford and Wrekin',
                    'VGL' => 'The Vale of Glamorgan',
                    'THR' => 'Thurrock',
                    'TOB' => 'Torbay',
                    'TOF' => 'Torfaen',
                    'TWH' => 'Tower Hamlets',
                    'TRF' => 'Trafford',
                    'WKF' => 'Wakefield',
                    'WLL' => 'Walsall',
                    'WFT' => 'Waltham Forest',
                    'WND' => 'Wandsworth',
                    'WRT' => 'Warrington',
                    'WAR' => 'Warwickshire',
                    'WBK' => 'West Berkshire',
                    'WDU' => 'West Dunbartonshire',
                    'WLN' => 'West Lothian',
                    'WNH' => 'West Northamptonshire',
                    'WSX' => 'West Sussex',
                    'WSM' => 'Westminster',
                    'WGN' => 'Wigan',
                    'WIL' => 'Wiltshire',
                    'WNM' => 'Windsor and Maidenhead',
                    'WRL' => 'Wirral',
                    'WOK' => 'Wokingham',
                    'WLV' => 'Wolverhampton',
                    'WOR' => 'Worcestershire',
                    'WRX' => 'Wrexham',
                    'YOR' => 'York',
                ],
            ]],
            [['AU', 'US'], [
                'AU' => [
                    'ACT' => 'Australian Capital Territory',
                    'NSW' => 'New South Wales',
                    'NT' => 'Northern Territory',
                    'QLD' => 'Queensland',
                    'SA' => 'South Australia',
                    'TAS' => 'Tasmania',
                    'VIC' => 'Victoria',
                    'WA' => 'Western Australia',
                ],
                'US' => [
                    'AL' => 'Alabama',
                    'AK' => 'Alaska',
                    'AS' => 'American Samoa',
                    'AZ' => 'Arizona',
                    'AR' => 'Arkansas',
                    'AA' => 'Armed Forces (AA)',
                    'AE' => 'Armed Forces (AE)',
                    'AP' => 'Armed Forces (AP)',
                    'CA' => 'California',
                    'CO' => 'Colorado',
                    'CT' => 'Connecticut',
                    'DE' => 'Delaware',
                    'DC' => 'District of Columbia',
                    'FL' => 'Florida',
                    'GA' => 'Georgia',
                    'GU' => 'Guam',
                    'HI' => 'Hawaii',
                    'ID' => 'Idaho',
                    'IL' => 'Illinois',
                    'IN' => 'Indiana',
                    'IA' => 'Iowa',
                    'KS' => 'Kansas',
                    'KY' => 'Kentucky',
                    'LA' => 'Louisiana',
                    'ME' => 'Maine',
                    'MH' => 'Marshall Islands',
                    'MD' => 'Maryland',
                    'MA' => 'Massachusetts',
                    'MI' => 'Michigan',
                    'FM' => 'Micronesia',
                    'MN' => 'Minnesota',
                    'MS' => 'Mississippi',
                    'MO' => 'Missouri',
                    'MT' => 'Montana',
                    'NE' => 'Nebraska',
                    'NV' => 'Nevada',
                    'NH' => 'New Hampshire',
                    'NJ' => 'New Jersey',
                    'NM' => 'New Mexico',
                    'NY' => 'New York',
                    'NC' => 'North Carolina',
                    'ND' => 'North Dakota',
                    'MP' => 'Northern Mariana Islands',
                    'OH' => 'Ohio',
                    'OK' => 'Oklahoma',
                    'OR' => 'Oregon',
                    'PW' => 'Palau',
                    'PA' => 'Pennsylvania',
                    'PR' => 'Puerto Rico',
                    'RI' => 'Rhode Island',
                    'SC' => 'South Carolina',
                    'SD' => 'South Dakota',
                    'TN' => 'Tennessee',
                    'TX' => 'Texas',
                    'UT' => 'Utah',
                    'VT' => 'Vermont',
                    'VI' => 'Virgin Islands',
                    'VA' => 'Virginia',
                    'WA' => 'Washington',
                    'WV' => 'West Virginia',
                    'WI' => 'Wisconsin',
                    'WY' => 'Wyoming',
                ],
            ]],
            [[], []],
        ];
    }

    /**
     * @return array
     */
    public function getCountriesDataProvider(): array
    {
        return [
            [['US', 'GB', 'LV'], ['LV' => 'Latvia', 'GB' => 'United Kingdom', 'US' => 'United States']],
            [['US', 'GB'], ['GB' => 'United Kingdom', 'US' => 'United States']],
            [['US'], ['US' => 'United States']],
            [['XX'], []],
            [[], []],
        ];
    }

    /**
     * @return array[]
     */
    public function setCountriesDataProvider(): array
    {
        return [
            [json_encode(['US', 'CA']), false, ['US', 'CA']],
            ['US', true, []],
            [['US', 'GB'], false, ['US', 'GB']],
        ];
    }
}
