@php($panels = [
    'nop' => [
        ['id' => 'nop-financial', 'title' => 'Revenue, Cost, and Net P&L per NOP', 'note' => null],
        ['id' => 'nop-margin', 'title' => 'Margin P&L per NOP', 'note' => 'Margin is calculated as total Net P&L divided by total Revenue. Zero revenue is shown without a margin.'],
    ],
    'monthly' => [
        ['id' => 'growth', 'title' => 'Revenue, Cost, and Net P&L Trend', 'note' => 'Follows the selected period. Select All Months for the annual trend.'],
        ['id' => 'monthly-margin', 'title' => 'Monthly Margin Trend', 'note' => 'Financial margin changes based on the months available in the dataset.'],
    ],
    'nop-pnl' => [
        ['id' => 'nop-profit-loss', 'title' => 'Profit and Loss Contribution per NOP', 'note' => 'The total profit of profit sites and the total loss of loss sites are shown separately.'],
        ['id' => 'nop-status', 'title' => 'Site Profit/Loss Composition per NOP', 'note' => 'A zero P&L value follows the Loss / Impas category.'],
    ],
    'city' => [
        ['id' => 'city-financial', 'title' => 'Profit and Loss per City', 'note' => 'All cities from the Data Potensi master are shown.'],
        ['id' => 'city-status', 'title' => 'Site Performance per City', 'note' => 'Sites without a city mapping are grouped as Belum dipetakan.'],
    ],
])
@foreach ($panels as $key => $charts)
    <section id="pnl-panel-{{ $key }}" data-pnl-panel="{{ $key }}" role="tabpanel" aria-labelledby="pnl-tab-{{ $key }}" hidden>
        <div class="row g-3 mb-3">
            @foreach ($charts as $chart)
                <div class="col-xl-6">
                    <div class="card h-100">
                        <div class="card-header"><h2 class="h6 mb-1">{{ $chart['title'] }}</h2>@if ($chart['note'])<p class="small text-body-secondary mb-0">{{ $chart['note'] }}</p>@endif</div>
                        <div class="card-body"><div class="pnl-chart-scroll"><div id="pnl-{{ $chart['id'] }}-chart" class="pnl-chart" aria-label="{{ $chart['title'] }}"></div></div></div>
                    </div>
                </div>
            @endforeach
        </div>
    </section>
@endforeach
