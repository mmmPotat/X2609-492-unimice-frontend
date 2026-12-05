<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\MoonShine\Support\EventFilters;
use App\Services\UniMice\Dto\EventDto;
use App\Services\UniMice\Endpoints\EventsEndpoint;
use App\Services\UniMice\UniMiceApiException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Выгрузка списка заявок в XLSX.
 *
 * Фильтры те же, что у экрана списка (EventFilters из query string) —
 * экспорт отдаёт ровно тот набор, который видит пользователь. Вне
 * пагинации: выгружается вся отфильтрованная выборка.
 */
final class EventsExportController extends Controller
{
    private const HEADERS = [
        'ID', 'Название', 'Статус', 'Тип', 'Категория', 'Город',
        'Начало', 'Окончание', 'Площадка', 'Поставщик', 'Участники', 'Создана',
    ];

    public function __construct(
        private readonly EventsEndpoint $events,
    ) {}

    public function __invoke(Request $request): BinaryFileResponse|RedirectResponse
    {
        $filters = EventFilters::fromRequest($request);

        try {
            $events = $this->events->list($filters->toApiFilters());
        } catch (UniMiceApiException $exception) {
            return redirect('/admin/page/events-page')
                ->with('exportError', 'Не удалось выгрузить заявки: '.$exception->getMessage());
        }

        $path = $this->buildFile(
            $events->filter(static fn (EventDto $event): bool => $filters->matches($event))->all(),
        );

        return response()
            ->download($path, 'zayavki-'.now()->format('Y-m-d_H-i').'.xlsx')
            ->deleteFileAfterSend();
    }

    /** @param list<EventDto> $events */
    private function buildFile(array $events): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();

        $sheet->fromArray(self::HEADERS, null, 'A1');
        $sheet->getStyle('A1:L1')->getFont()->setBold(true);

        $row = 2;

        foreach ($events as $event) {
            $sheet->fromArray([
                $event->id,
                $event->title,
                $event->status->name,
                $event->type->name,
                $event->category->name,
                $event->city?->name,
                $event->startDate?->format('d.m.Y') ?? '',
                $event->finishDate?->format('d.m.Y') ?? '',
                $event->venue ?? '',
                $event->supplierName ?? '',
                $event->participantsCount,
                $event->createdAt?->format('d.m.Y H:i') ?? '',
            ], null, 'A'.$row);

            $row++;
        }

        foreach (range('A', 'L') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $path = tempnam(sys_get_temp_dir(), 'unimice-events');

        if ($path === false) {
            throw new \RuntimeException('Не удалось создать временный файл для выгрузки');
        }

        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }
}
