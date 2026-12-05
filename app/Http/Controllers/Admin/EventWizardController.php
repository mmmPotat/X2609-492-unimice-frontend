<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\MoonShine\Pages\EventCreatePage;
use App\Services\UniMice\Dto\EventDto;
use App\Services\UniMice\Endpoints\EventsEndpoint;
use App\Services\UniMice\Endpoints\SuppliersEndpoint;
use App\Services\UniMice\Endpoints\UsersEndpoint;
use App\Services\UniMice\UniMiceApiException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Действия мастера создания заявки (шаги «Площадка → Зал →
 * Оборудование → Питание → Доп. услуги»). Каждое действие — POST
 * с редиректом обратно на страницу wizard'а с ?eventId&step=.
 *
 * PATCH /events/{id} требует полный набор обязательных полей, поэтому
 * перед привязкой площадки заявка перечитывается и тело собирается
 * из текущего состояния.
 */
final class EventWizardController extends Controller
{
    private const MESSAGES = [
        'supplierId.required' => 'Выберите площадку.',
        'amenityId.required' => 'Выберите зал.',
        'name.required' => 'Укажите название.',
        'description.required' => 'Укажите описание.',
        'categoryId.required' => 'Выберите категорию услуги.',
        'budget.numeric' => 'Бюджет должен быть числом.',
        'budget.min' => 'Бюджет не может быть отрицательным.',
    ];

    public function __construct(
        private readonly EventsEndpoint $events,
        private readonly SuppliersEndpoint $suppliers,
        private readonly UsersEndpoint $users,
    ) {}

    /** Шаг «Поиск площадки»: привязка поставщика к заявке. */
    public function selectSupplier(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'eventId' => ['required', 'integer', 'min:1'],
            'supplierId' => ['required', 'integer', 'min:1'],
        ], self::MESSAGES);

        return $this->run(
            (int) $validated['eventId'],
            'hall',
            function (EventDto $event) use ($validated): void {
                $this->events->update((int) $validated['eventId'], [
                    ...$this->eventPayload($event),
                    'supplierId' => (int) $validated['supplierId'],
                ]);
            },
            'Площадка выбрана. Теперь выберите зал.',
        );
    }

    /** «Нет подходящей площадки/оборудования» — запрос на добавление. */
    public function requestSupplier(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'eventId' => ['required', 'integer', 'min:1'],
            'step' => ['nullable', 'string', 'max:20'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:5000'],
        ], self::MESSAGES);

        $eventId = (int) $validated['eventId'];
        $step = $validated['step'] ?? 'supplier';

        return $this->run(
            $eventId,
            $step,
            function () use ($validated): void {
                $this->suppliers->request([
                    'name' => $validated['name'],
                    'description' => $validated['description'],
                    'userId' => $this->users->me()->id,
                ]);
            },
            'Запрос отправлен. Мы добавим площадку в каталог.',
        );
    }

    /** Шаг «Выбор зала»: добавление зала площадки как услуги заявки. */
    public function addHall(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'eventId' => ['required', 'integer', 'min:1'],
            'amenityId' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:255'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'categoryId' => ['nullable', 'integer', 'min:1'],
        ], self::MESSAGES);

        $eventId = (int) $validated['eventId'];

        return $this->run(
            $eventId,
            'equipment',
            function (EventDto $event) use ($validated, $eventId): void {
                $this->events->addAmenity($eventId, [
                    'amenityId' => (int) $validated['amenityId'],
                    'categoryId' => (int) ($validated['categoryId'] ?? 9),
                    'name' => $validated['name'],
                    'count' => 1,
                    'unit' => 'шт.',
                    'price' => (float) ($validated['price'] ?? 0),
                    'expense' => 0,
                    'supplierId' => $event->supplier?->id,
                    'signedContract' => false,
                    'additionalData' => new \stdClass,
                ]);
            },
            'Зал добавлен в заявку.',
        );
    }

    /** Шаг «Добавление питания». */
    public function addMeal(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'eventId' => ['required', 'integer', 'min:1'],
            'budget' => ['nullable', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:5000'],
            'comment' => ['nullable', 'string', 'max:5000'],
        ], self::MESSAGES);

        $eventId = (int) $validated['eventId'];

        return $this->run(
            $eventId,
            'meal',
            function (EventDto $event) use ($validated, $eventId): void {
                $this->events->addAmenity($eventId, [
                    'name' => 'Питание',
                    'categoryId' => 14,
                    'count' => 1,
                    'unit' => 'шт.',
                    'price' => 0,
                    'expense' => 0,
                    'budget' => (float) ($validated['budget'] ?? 0),
                    'description' => $validated['description'] ?? '',
                    'comment' => $validated['comment'] ?? '',
                    'supplierId' => $event->supplier?->id,
                    'signedContract' => false,
                    'additionalData' => new \stdClass,
                ]);
            },
            'Питание добавлено в заявку.',
        );
    }

    /** Шаг «Дополнительные услуги»: упрощённая форма (категория + название). */
    public function addExtra(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'eventId' => ['required', 'integer', 'min:1'],
            'categoryId' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:255'],
            'budget' => ['nullable', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:5000'],
            'comment' => ['nullable', 'string', 'max:5000'],
        ], self::MESSAGES);

        $eventId = (int) $validated['eventId'];

        return $this->run(
            $eventId,
            'extra',
            function (EventDto $event) use ($validated, $eventId): void {
                $this->events->addAmenity($eventId, [
                    'name' => $validated['name'],
                    'categoryId' => (int) $validated['categoryId'],
                    'count' => 1,
                    'unit' => 'шт.',
                    'price' => 0,
                    'expense' => 0,
                    'budget' => (float) ($validated['budget'] ?? 0),
                    'description' => $validated['description'] ?? '',
                    'comment' => $validated['comment'] ?? '',
                    'supplierId' => $event->supplier?->id,
                    'signedContract' => false,
                    'additionalData' => new \stdClass,
                ]);
            },
            'Услуга добавлена в заявку.',
        );
    }

    /** Удаление услуги из заявки (таб «Дополнительные услуги»). */
    public function deleteAmenity(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'eventId' => ['required', 'integer', 'min:1'],
            'amenityByEventId' => ['required', 'integer', 'min:1'],
        ], self::MESSAGES);

        $eventId = (int) $validated['eventId'];

        return $this->run(
            $eventId,
            'extra',
            function () use ($validated, $eventId): void {
                $this->events->deleteAmenity($eventId, (int) $validated['amenityByEventId']);
            },
            'Услуга удалена из заявки.',
        );
    }

    /**
     * Выполнение действия с единой обработкой ошибок API:
     * успех — flash + редирект на шаг $nextStep, ошибка API — flash ошибки.
     *
     * @param  callable(EventDto): void  $action
     */
    private function run(int $eventId, string $nextStep, callable $action, string $success): RedirectResponse
    {
        $redirect = redirect()->to($this->wizardUrl($eventId, $nextStep));

        try {
            $action($this->events->get($eventId));
        } catch (UniMiceApiException $exception) {
            return $redirect->with('wizardError', $exception->getMessage());
        }

        return $redirect->with('wizardSuccess', $success);
    }

    private function wizardUrl(int $eventId, string $step): string
    {
        return '/admin/page/'.EventCreatePage::URI.'?eventId='.$eventId.'&step='.$step;
    }

    /**
     * Полное тело SaveEventRequest из текущего состояния заявки
     * (PATCH отвергает неполные наборы).
     *
     * @return array<string, mixed>
     */
    private function eventPayload(EventDto $event): array
    {
        return [
            'title' => $event->title,
            'description' => $event->description ?? '',
            'statusId' => $event->status->id,
            'typeId' => $event->type->id,
            'categoryId' => $event->category->id,
            'cityId' => $event->city?->id ?? 0,
            'clientInitiatorId' => $event->clientInitiator?->id ?? 0,
            'agencyLegalEntityId' => $event->agencyLegalEntity?->id ?? 0,
            'startDate' => $event->startDate?->format('Y-m-d'),
            'finishDate' => $event->finishDate?->format('Y-m-d'),
            'participantsCount' => $event->participantsCount,
            'supplierId' => $event->supplier?->id,
            'supplierName' => $event->supplierName,
            'venue' => $event->venue,
            'clientLegalEntityId' => $event->clientLegalEntity?->id,
            'clientObserverId' => $event->clientObserver?->id,
            'agencyManagerId' => $event->agencyManager?->id,
            'agencyObserverId' => $event->agencyObserver?->id,
            'clientContractId' => null,
            'cancellationPolicy' => null,
        ];
    }
}
