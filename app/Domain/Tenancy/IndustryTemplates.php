<?php

namespace App\Domain\Tenancy;

use App\Domain\Booking\Models\Service;
use App\Domain\Shared\DomainException;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Organization;
use Illuminate\Support\Facades\DB;

/**
 * Ready-made starting points for the kinds of business Broner serves. A
 * template gives a first place with typical opening hours and a list of
 * typical services with lengths and example prices, named in the business's
 * own language. The owner edits everything afterwards; nothing here is a rule.
 *
 * Prices are rough examples in UZS for a starting point, not market data.
 */
class IndustryTemplates
{
    /**
     * @var array<string, array{icon: string, name: array<string, string>, opens_at: string, closes_at: string, services: list<array{name: array<string, string>, minutes: int, price: int}>}>
     */
    private const TEMPLATES = [
        'barbershop' => [
            'icon' => 'scissors',
            'name' => ['uz' => 'Sartaroshxona', 'ru' => 'Барбершоп', 'en' => 'Barbershop'],
            'opens_at' => '09:00', 'closes_at' => '21:00',
            'services' => [
                ['name' => ['uz' => 'Soch olish', 'ru' => 'Мужская стрижка', 'en' => 'Haircut'], 'minutes' => 45, 'price' => 120_000],
                ['name' => ['uz' => 'Soqol olish', 'ru' => 'Стрижка бороды', 'en' => 'Beard trim'], 'minutes' => 30, 'price' => 70_000],
                ['name' => ['uz' => 'Soch va soqol', 'ru' => 'Стрижка и борода', 'en' => 'Haircut and beard'], 'minutes' => 75, 'price' => 180_000],
                ['name' => ['uz' => 'Bolalar soch olishi', 'ru' => 'Детская стрижка', 'en' => 'Kids haircut'], 'minutes' => 40, 'price' => 80_000],
            ],
        ],
        'beauty' => [
            'icon' => 'sparkle',
            'name' => ['uz' => "Go'zallik saloni", 'ru' => 'Салон красоты', 'en' => 'Beauty salon'],
            'opens_at' => '09:00', 'closes_at' => '20:00',
            'services' => [
                ['name' => ['uz' => 'Manikyur', 'ru' => 'Маникюр', 'en' => 'Manicure'], 'minutes' => 60, 'price' => 150_000],
                ['name' => ['uz' => 'Pedikyur', 'ru' => 'Педикюр', 'en' => 'Pedicure'], 'minutes' => 75, 'price' => 200_000],
                ['name' => ['uz' => 'Ayollar soch turmagi', 'ru' => 'Женская стрижка', 'en' => "Women's haircut"], 'minutes' => 60, 'price' => 200_000],
                ['name' => ['uz' => "Soch bo'yash", 'ru' => 'Окрашивание волос', 'en' => 'Hair colouring'], 'minutes' => 120, 'price' => 450_000],
                ['name' => ['uz' => 'Qosh va kiprik', 'ru' => 'Брови и ресницы', 'en' => 'Brows and lashes'], 'minutes' => 45, 'price' => 100_000],
            ],
        ],
        'clinic' => [
            'icon' => 'stethoscope',
            'name' => ['uz' => 'Klinika', 'ru' => 'Клиника', 'en' => 'Medical clinic'],
            'opens_at' => '08:00', 'closes_at' => '18:00',
            'services' => [
                ['name' => ['uz' => "Shifokor ko'rigi", 'ru' => 'Приём врача', 'en' => 'Doctor visit'], 'minutes' => 30, 'price' => 200_000],
                ['name' => ['uz' => "Takroriy ko'rik", 'ru' => 'Повторный приём', 'en' => 'Follow-up visit'], 'minutes' => 20, 'price' => 120_000],
                ['name' => ['uz' => 'UZI tekshiruvi', 'ru' => 'УЗИ', 'en' => 'Ultrasound scan'], 'minutes' => 30, 'price' => 180_000],
                ['name' => ['uz' => 'Tahlil topshirish', 'ru' => 'Сдача анализов', 'en' => 'Lab test'], 'minutes' => 15, 'price' => 60_000],
            ],
        ],
        'dental' => [
            'icon' => 'smile',
            'name' => ['uz' => 'Stomatologiya', 'ru' => 'Стоматология', 'en' => 'Dental clinic'],
            'opens_at' => '09:00', 'closes_at' => '19:00',
            'services' => [
                ['name' => ['uz' => "Ko'rik va maslahat", 'ru' => 'Осмотр и консультация', 'en' => 'Check-up'], 'minutes' => 30, 'price' => 100_000],
                ['name' => ['uz' => 'Tish tozalash', 'ru' => 'Чистка зубов', 'en' => 'Teeth cleaning'], 'minutes' => 60, 'price' => 400_000],
                ['name' => ['uz' => 'Plomba qo\'yish', 'ru' => 'Пломба', 'en' => 'Filling'], 'minutes' => 60, 'price' => 500_000],
                ['name' => ['uz' => 'Tish oqartirish', 'ru' => 'Отбеливание зубов', 'en' => 'Teeth whitening'], 'minutes' => 90, 'price' => 1_200_000],
            ],
        ],
        'spa' => [
            'icon' => 'heart',
            'name' => ['uz' => 'Massaj va SPA', 'ru' => 'Массаж и СПА', 'en' => 'Massage and spa'],
            'opens_at' => '10:00', 'closes_at' => '22:00',
            'services' => [
                ['name' => ['uz' => 'Klassik massaj', 'ru' => 'Классический массаж', 'en' => 'Classic massage'], 'minutes' => 60, 'price' => 250_000],
                ['name' => ['uz' => "Bo'yin va yelka massaji", 'ru' => 'Массаж шеи и плеч', 'en' => 'Neck and shoulder massage'], 'minutes' => 30, 'price' => 150_000],
                ['name' => ['uz' => 'SPA dasturi', 'ru' => 'СПА-программа', 'en' => 'Spa programme'], 'minutes' => 120, 'price' => 600_000],
            ],
        ],
        'fitness' => [
            'icon' => 'dumbbell',
            'name' => ['uz' => 'Fitnes va murabbiy', 'ru' => 'Фитнес и тренер', 'en' => 'Fitness and coaching'],
            'opens_at' => '07:00', 'closes_at' => '22:00',
            'services' => [
                ['name' => ['uz' => "Shaxsiy mashg'ulot", 'ru' => 'Персональная тренировка', 'en' => 'Personal training'], 'minutes' => 60, 'price' => 150_000],
                ['name' => ['uz' => 'Yoga darsi', 'ru' => 'Занятие йогой', 'en' => 'Yoga session'], 'minutes' => 60, 'price' => 100_000],
                ['name' => ['uz' => 'Tanishuv mashg\'uloti', 'ru' => 'Вводная тренировка', 'en' => 'Introductory session'], 'minutes' => 30, 'price' => 50_000],
            ],
        ],
        'car' => [
            'icon' => 'wrench',
            'name' => ['uz' => 'Avtoservis va avtomoyka', 'ru' => 'Автосервис и мойка', 'en' => 'Car service and wash'],
            'opens_at' => '08:00', 'closes_at' => '20:00',
            'services' => [
                ['name' => ['uz' => 'Avtomoyka', 'ru' => 'Мойка', 'en' => 'Car wash'], 'minutes' => 30, 'price' => 60_000],
                ['name' => ['uz' => 'Kompleks yuvish', 'ru' => 'Комплексная мойка', 'en' => 'Full wash'], 'minutes' => 60, 'price' => 120_000],
                ['name' => ['uz' => 'Moy almashtirish', 'ru' => 'Замена масла', 'en' => 'Oil change'], 'minutes' => 45, 'price' => 150_000],
                ['name' => ['uz' => 'Diagnostika', 'ru' => 'Диагностика', 'en' => 'Diagnostics'], 'minutes' => 60, 'price' => 200_000],
            ],
        ],
        'education' => [
            'icon' => 'book',
            'name' => ['uz' => "O'quv markazi va repetitor", 'ru' => 'Учебный центр и репетитор', 'en' => 'Tutoring and courses'],
            'opens_at' => '09:00', 'closes_at' => '20:00',
            'services' => [
                ['name' => ['uz' => 'Individual dars', 'ru' => 'Индивидуальное занятие', 'en' => 'One-to-one lesson'], 'minutes' => 60, 'price' => 150_000],
                ['name' => ['uz' => 'Imtihonga tayyorlov', 'ru' => 'Подготовка к экзамену', 'en' => 'Exam preparation'], 'minutes' => 90, 'price' => 220_000],
                ['name' => ['uz' => 'Daraja aniqlash', 'ru' => 'Определение уровня', 'en' => 'Level assessment'], 'minutes' => 30, 'price' => 50_000],
            ],
        ],
    ];

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys(self::TEMPLATES);
    }

    /**
     * Every template in one language, for choosing one.
     *
     * @return list<array{key: string, icon: string, name: string, opens_at: string, closes_at: string, services: list<array{name: string, duration_minutes: int, price_minor: int}>}>
     */
    public function catalogue(string $locale, ?string $servicesLocale = null): array
    {
        return array_map(function (string $key) use ($locale, $servicesLocale) {
            $template = $this->describe($key, $locale);
            // Services are shown as they will be created: in the business's own language.
            if ($servicesLocale !== null) {
                $template['services'] = $this->describe($key, $servicesLocale)['services'];
            }

            return $template;
        }, $this->keys());
    }

    /**
     * Start a business from a template. Adds a first place if there is none and
     * the template's services that are not there yet; never changes or removes
     * what the owner already has.
     *
     * @return array{branches_added: int, services_added: int}
     */
    public function apply(Organization $org, string $key): array
    {
        if (! isset(self::TEMPLATES[$key])) {
            throw new DomainException('industry.not_found', 'There is no such template.', 404);
        }
        $template = $this->describe($key, $org->default_locale);

        return DB::transaction(function () use ($org, $key, $template) {
            $branchesAdded = 0;
            if (! Branch::where('organization_id', $org->id)->exists()) {
                Branch::create([
                    'organization_id' => $org->id,
                    'name' => ['uz' => 'Asosiy filial', 'ru' => 'Основной филиал', 'en' => 'Main place'][$org->default_locale] ?? 'Main place',
                    'opens_at' => $template['opens_at'],
                    'closes_at' => $template['closes_at'],
                ]);
                $branchesAdded = 1;
            }

            $existing = Service::where('organization_id', $org->id)->pluck('name')->map(fn (string $n) => mb_strtolower($n))->all();
            $servicesAdded = 0;
            foreach ($template['services'] as $service) {
                if (in_array(mb_strtolower($service['name']), $existing, true)) {
                    continue;
                }
                Service::create([
                    'organization_id' => $org->id,
                    'name' => $service['name'],
                    'duration_minutes' => $service['duration_minutes'],
                    'price_minor' => $service['price_minor'],
                    'deposit_minor' => 0,
                ]);
                $servicesAdded++;
            }

            $org->update(['industry' => $key]);

            return ['branches_added' => $branchesAdded, 'services_added' => $servicesAdded];
        });
    }

    /**
     * @return array{key: string, icon: string, name: string, opens_at: string, closes_at: string, services: list<array{name: string, duration_minutes: int, price_minor: int}>}
     */
    private function describe(string $key, string $locale): array
    {
        $template = self::TEMPLATES[$key];
        $in = fn (array $names) => $names[$locale] ?? $names['en'];

        return [
            'key' => $key,
            'icon' => $template['icon'],
            'name' => $in($template['name']),
            'opens_at' => $template['opens_at'],
            'closes_at' => $template['closes_at'],
            'services' => array_map(fn (array $s) => [
                'name' => $in($s['name']),
                'duration_minutes' => $s['minutes'],
                'price_minor' => $s['price'] * 100,
            ], $template['services']),
        ];
    }
}
