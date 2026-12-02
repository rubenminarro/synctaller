import type { ChartConfiguration, TooltipItem } from 'chart.js'
import type { ChartProps } from '@/components/ui/Chart'

const SERIES_COLORS = ['primary', 'green', 'orange', 'purple', 'cyan', 'red', 'yellow', 'pink']

export interface ChartTheme {
  series: string[]
  grid: string
  text: string
  surface: string
  tooltip: string
  font: string
}

/**
 * Color de una variable de Tabler como `rgba(…)`. Tabler usa `oklch()` y `light-dark()`, que Chart.js no interpreta:
 * el navegador resuelve la variable en un elemento y un canvas de 1×1 la convierte a RGB.
 */
function resolveColor(name: string, fallback: string): string {
  const probe = document.createElement('span')
  probe.style.color = `var(--tblr-${name})`
  probe.style.display = 'none'
  document.body.appendChild(probe)
  const computed = getComputedStyle(probe).color
  probe.remove()

  const context = document.createElement('canvas').getContext('2d', { willReadFrequently: true })
  if (!computed || !context) return fallback
  context.fillStyle = computed
  context.fillRect(0, 0, 1, 1)
  const [r, g, b, a] = context.getImageData(0, 0, 1, 1).data
  return a === 0 ? fallback : `rgba(${r}, ${g}, ${b}, ${(a / 255).toFixed(2)})`
}

/** Colores y fuente del tema vigente (claro u oscuro, color principal y tipografía del usuario). */
export function readTheme(): ChartTheme {
  return {
    series: SERIES_COLORS.map((name) => resolveColor(name, '#206bc4')),
    grid: resolveColor('border-color', '#e6e7e9'),
    text: resolveColor('secondary', '#667382'),
    surface: resolveColor('bg-surface', '#ffffff'),
    tooltip: resolveColor('dark', '#1d273b'),
    font: getComputedStyle(document.body).fontFamily,
  }
}

export type BuiltChartConfig = ChartConfiguration<'bar'> | ChartConfiguration<'doughnut'>

/** Configuración de Chart.js para un gráfico de los reportes. */
export function buildConfig(props: ChartProps, theme: ChartTheme, format: (value: number) => string): BuiltChartConfig {
  const { type, labels, series, integer, colorPerBar } = props
  const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false
  const tooltip = {
    backgroundColor: theme.tooltip,
    padding: 10,
    cornerRadius: 6,
    boxPadding: 4,
    usePointStyle: true,
    titleFont: { weight: 600 as const },
  }
  const common = {
    responsive: true,
    maintainAspectRatio: false,
    locale: 'es-PY',
    animation: reducedMotion ? (false as const) : { duration: 400 },
  }
  const legendLabels = { usePointStyle: true, pointStyle: 'circle' as const, padding: 16, color: theme.text }

  if (type === 'donut') {
    return {
      type: 'doughnut',
      data: {
        labels,
        datasets: [{ label: series[0]?.name ?? '', data: series[0]?.data ?? [], backgroundColor: theme.series, borderColor: theme.surface, borderWidth: labels.length > 1 ? 2 : 0, hoverOffset: 6 }],
      },
      options: {
        ...common,
        cutout: '68%',
        layout: { padding: 6 },
        plugins: {
          legend: { position: 'bottom', labels: legendLabels },
          tooltip: { ...tooltip, callbacks: { label: (item: TooltipItem<'doughnut'>) => ` ${item.label}: ${format(item.parsed)}` } },
        },
      },
    }
  }

  const horizontal = type === 'horizontalBar'
  const valueAxis = {
    beginAtZero: true,
    border: { display: false, dash: [4, 4] },
    grid: { color: theme.grid },
    ticks: { color: theme.text, precision: integer ? 0 : undefined, callback: (value: string | number) => format(Number(value)) },
  }
  const categoryAxis = {
    border: { display: false },
    grid: { display: false },
    ticks: { color: theme.text },
  }

  return {
    type: 'bar',
    data: {
      labels,
      datasets: series.map((serie, index) => ({
        label: serie.name,
        data: serie.data,
        backgroundColor: colorPerBar ? theme.series : theme.series[index % theme.series.length],
        borderRadius: 6,
        borderSkipped: 'start' as const,
        maxBarThickness: 48,
        barPercentage: 0.75,
        categoryPercentage: 0.8,
      })),
    },
    options: {
      ...common,
      indexAxis: horizontal ? 'y' : 'x',
      interaction: { mode: 'index', intersect: false },
      scales: horizontal ? { x: valueAxis, y: categoryAxis } : { x: categoryAxis, y: valueAxis },
      plugins: {
        legend: { display: series.length > 1, position: 'bottom', labels: legendLabels },
        tooltip: {
          ...tooltip,
          callbacks: { label: (item: TooltipItem<'bar'>) => ` ${item.dataset.label}: ${format((horizontal ? item.parsed.x : item.parsed.y) ?? 0)}` },
        },
      },
    },
  }
}
