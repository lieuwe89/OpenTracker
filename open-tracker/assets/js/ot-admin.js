/**
 * OpenTracker — Admin Dashboard Charts
 *
 * Initialises the Chart.js line charts: visits/visitors and average time per day.
 *
 * @package OpenTracker
 */
(function () {
	'use strict';

	var data = window.otAdminData;
	if ( ! data ) {
		return;
	}

	function formatDuration( seconds ) {
		seconds = Math.round( seconds );
		return seconds < 60 ? seconds + 's' : Math.floor( seconds / 60 ) + 'm ' + ( seconds % 60 ) + 's';
	}

	function lineDataset( label, values, color ) {
		return {
			label: label,
			data: values,
			borderColor: color,
			backgroundColor: color,
			borderWidth: 2,
			cubicInterpolationMode: 'monotone',
			pointRadius: 3,
			pointBorderColor: '#fff',
			pointBorderWidth: 1,
			pointHoverRadius: 6,
		};
	}

	/**
	 * Draw a line chart; format turns a y value into text for axis and tooltip.
	 */
	function lineChart( id, datasets, format, yTicks ) {
		var canvas = document.getElementById( id );
		if ( ! canvas ) {
			return;
		}

		new Chart( canvas.getContext( '2d' ), {
			type: 'line',
			data: { labels: data.chartLabels, datasets: datasets },
			options: {
				responsive: true,
				maintainAspectRatio: false,
				interaction: { intersect: false, mode: 'index' },
				plugins: {
					legend: {
						display: datasets.length > 1,
						align: 'end',
						labels: { usePointStyle: true, boxHeight: 7, color: '#475569' },
					},
					tooltip: {
						backgroundColor: '#1e293b',
						titleColor: '#f8fafc',
						bodyColor: '#f8fafc',
						padding: 12,
						cornerRadius: 8,
						displayColors: datasets.length > 1,
						callbacks: {
							label: function ( item ) {
								return item.dataset.label + ': ' + format( item.parsed.y );
							}
						}
					}
				},
				scales: {
					x: {
						grid: { display: false },
						ticks: { font: { size: 11 }, color: '#64748b', maxRotation: 45 },
						border: { display: false },
					},
					y: {
						beginAtZero: true,
						grid: { color: '#f1f5f9' },
						ticks: Object.assign( { font: { size: 11 }, color: '#64748b', callback: format }, yTicks ),
						border: { display: false },
					}
				}
			}
		} );
	}

	function init() {
		lineChart(
			'ot-visits-chart',
			[
				lineDataset( 'Visits', data.chartValues, '#3b82f6' ),
				lineDataset( 'Unique visitors', data.chartVisitors, '#d97706' ),
			],
			function ( value ) { return Number( value ).toLocaleString(); },
			{ precision: 0 }
		);
		lineChart(
			'ot-time-chart',
			[ lineDataset( 'Average time', data.chartTimes, '#3b82f6' ) ],
			formatDuration,
			{ maxTicksLimit: 5 }
		);
	}

	// Run when DOM is ready.
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

})();
