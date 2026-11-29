<?php

namespace App\Filament\Widgets;

use App\Models\Administrator;
use App\Modules\Admin\AdminTrends;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;

final class AdminTrend extends ChartWidget
{
    protected ?string $pollingInterval = null;

    protected static bool $isLazy = false;

    protected ?string $maxHeight = '15rem';

    #[Locked]
    public string $series = 'registrations';

    #[Locked]
    public int $days = 30;

    #[Unexposed]
    public function getHeading(): string
    {
        return AdminTrends::CHARTS[$this->series][0] ?? 'Activity';
    }

    #[Unexposed]
    public function getDescription(): string
    {
        return 'Last '.$this->days.' calendar days'.($this->series === 'reports' ? ' · Top 8 categories' : '');
    }

    protected function getType(): string
    {
        return in_array($this->series, ['registrations', 'communities'], true) ? 'line' : 'bar';
    }

    protected function getOptions(): RawJs
    {
        $horizontal = $this->getType() === 'bar' ? 'true' : 'false';

        return RawJs::make(<<<JS
            (() => {
                const horizontal = {$horizontal};
                const color = () => getComputedStyle(document.documentElement).getPropertyValue('--gk-muted').trim();
                const valueAxis = { beginAtZero: true, ticks: { precision: 0, color } };
                const labelAxis = { ticks: { color, maxRotation: 0, autoSkip: true } };
                return {
                    animation: { duration: 0 },
                    plugins: { legend: { display: false } },
                    indexAxis: horizontal ? 'y' : 'x',
                    scales: horizontal ? { x: valueAxis, y: labelAxis } : { x: labelAxis, y: valueAxis },
                };
            })()
            JS);
    }

    #[Unexposed]
    public function getChartAssistiveContent(): Htmlable
    {
        $data = $this->getCachedData();
        $values = $data['datasets'][0]['data'] ?? [];
        $labels = $data['labels'] ?? [];
        $items = array_map(fn ($label, $count) => '<li>'.e($label).': '.e($count).'</li>', $labels, $values);

        return new HtmlString($items === [] ? 'No records in this period.' : '<ul>'.implode('', $items).'</ul>');
    }

    protected function getData(): array
    {
        $actor = Auth::guard('admin')->user();
        abort_unless($actor instanceof Administrator, 403);
        $series = app(AdminTrends::class)->series($actor, $this->series, $this->days);
        if ($series === []) {
            return [];
        }

        return ['labels' => array_keys($series), 'datasets' => [['data' => array_values($series), 'borderWidth' => 2, 'pointRadius' => 2, 'tension' => 0.2]]];
    }
}
