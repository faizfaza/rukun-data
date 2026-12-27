{{-- Plugin Chart.js: menulis jumlah di ujung setiap batang grafik dashboard. --}}
<script>
    window.filamentChartJsPlugins ??= [];

    if (! window.filamentChartJsPlugins.some((plugin) => plugin.id === 'angkaBatang')) {
        window.filamentChartJsPlugins.push({
            id: 'angkaBatang',
            beforeInit(chart) {
                const ticks = chart.config.options?.scales?.y?.ticks;

                if (chart.config.type !== 'bar' || ! ticks) {
                    return;
                }

                // Di layar sempit label panjang dipotong di akhir, bukan di awal.
                ticks.callback = function (value) {
                    const label = String(this.getLabelForValue(value));

                    if (this.chart.width >= 480) {
                        return label;
                    }

                    const pendek = label.replace(' sampai ', ' s.d. ');

                    return pendek.length > 19 ? pendek.slice(0, 18) + '…' : pendek;
                };
            },
            afterDatasetsDraw(chart) {
                if (chart.config.type !== 'bar' || chart.options.indexAxis !== 'y') {
                    return;
                }

                const { ctx } = chart;
                const angka = new Intl.NumberFormat('id-ID');

                ctx.save();
                ctx.fillStyle = '#445451';
                ctx.font = '600 12px ' + getComputedStyle(chart.canvas).fontFamily;
                ctx.textAlign = 'left';
                ctx.textBaseline = 'middle';

                chart.getDatasetMeta(0).data.forEach((batang, i) => {
                    ctx.fillText(angka.format(chart.data.datasets[0].data[i] ?? 0), batang.x + 8, batang.y);
                });

                ctx.restore();
            },
        });
    }
</script>
