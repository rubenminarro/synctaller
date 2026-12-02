import { act, render, screen } from '@testing-library/react'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { ChartConfiguration, TooltipItem } from 'chart.js'

// jsdom no dibuja en canvas: se simula Chart.js y se revisa la configuración que recibe.
const created: { config: ChartConfiguration; destroy: ReturnType<typeof vi.fn> }[] = []

vi.mock('chart.js', () => {
  class Chart {
    static defaults = { font: { family: '' } }
    static register = vi.fn()
    destroy = vi.fn()
    constructor(_canvas: HTMLCanvasElement, config: ChartConfiguration) {
      created.push({ config, destroy: this.destroy })
    }
  }
  return { Chart, ArcElement: {}, BarController: {}, BarElement: {}, CategoryScale: {}, DoughnutController: {}, Legend: {}, LinearScale: {}, Tooltip: {} }
})

const { default: ChartCanvas } = await import('@/components/ui/ChartCanvas')

type AnyOptions = Record<string, any> // eslint-disable-line @typescript-eslint/no-explicit-any

function lastConfig() {
  const config = created.at(-1)!.config
  return { config, options: config.options as AnyOptions, datasets: config.data.datasets as AnyOptions[] }
}

const guarani = (value: number) => `Gs. ${value}`

beforeEach(() => {
  created.length = 0
  // Sin canvas real, los colores usan su valor de respaldo.
  vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(null)
})

describe('ChartCanvas', () => {
  it('arma barras verticales con el formato en el eje y en el tooltip', () => {
    render(<ChartCanvas type="bar" label="Facturado por mes" labels={['ene', 'feb']} series={[{ name: 'Facturado', data: [100, 200] }]} formatValue={guarani} />)

    expect(screen.getByRole('img', { name: 'Facturado por mes' })).toBeInTheDocument()
    const { config, options, datasets } = lastConfig()
    expect(config.type).toBe('bar')
    expect(options.indexAxis).toBe('x')
    expect(config.data.labels).toEqual(['ene', 'feb'])
    expect(datasets[0].data).toEqual([100, 200])
    expect(typeof datasets[0].backgroundColor).toBe('string')
    expect(options.scales.y.ticks.callback(1500)).toBe('Gs. 1500')
    const item = { dataset: { label: 'Facturado' }, parsed: { x: 0, y: 200 } } as unknown as TooltipItem<'bar'>
    expect(options.plugins.tooltip.callbacks.label(item)).toBe(' Facturado: Gs. 200')
    expect(options.plugins.legend.display).toBe(false)
  })

  it('pone el eje de valores abajo en las barras horizontales', () => {
    render(<ChartCanvas type="horizontalBar" label="Venta" labels={['Ana']} series={[{ name: 'Venta', data: [50] }]} formatValue={guarani} />)

    const { options } = lastConfig()
    expect(options.indexAxis).toBe('y')
    expect(options.scales.x.ticks.callback(50)).toBe('Gs. 50')
    const item = { dataset: { label: 'Venta' }, parsed: { x: 50, y: 0 } } as unknown as TooltipItem<'bar'>
    expect(options.plugins.tooltip.callbacks.label(item)).toBe(' Venta: Gs. 50')
  })

  it('da un color por barra y marcas enteras cuando se pide', () => {
    render(<ChartCanvas type="bar" label="Por estado" labels={['a', 'b']} series={[{ name: 'Presupuestos', data: [1, 3] }]} integer colorPerBar />)

    const { options, datasets } = lastConfig()
    expect(Array.isArray(datasets[0].backgroundColor)).toBe(true)
    expect(options.scales.y.ticks.precision).toBe(0)
  })

  it('arma el anillo con la leyenda abajo y el tooltip formateado', () => {
    render(<ChartCanvas type="donut" label="Medios" labels={['Efectivo', 'Tarjeta']} series={[{ name: 'Cobrado', data: [10, 20] }]} formatValue={guarani} />)

    const { config, options, datasets } = lastConfig()
    expect(config.type).toBe('doughnut')
    expect(datasets[0].data).toEqual([10, 20])
    expect(options.plugins.legend.position).toBe('bottom')
    const item = { label: 'Tarjeta', parsed: 20 } as unknown as TooltipItem<'doughnut'>
    expect(options.plugins.tooltip.callbacks.label(item)).toBe(' Tarjeta: Gs. 20')
    expect(datasets[0].borderWidth).toBe(2)
  })

  it('no dibuja el borde separador cuando el anillo tiene un solo valor', () => {
    render(<ChartCanvas type="donut" label="Medios" labels={['Transferencia']} series={[{ name: 'Cobrado', data: [55] }]} />)

    expect(lastConfig().datasets[0].borderWidth).toBe(0)
  })

  it('no recrea el gráfico si los datos no cambian y lo destruye al desmontarse', () => {
    const props = { type: 'bar' as const, label: 'X', labels: ['a'], series: [{ name: 'S', data: [1] }] }
    const { rerender, unmount } = render(<ChartCanvas {...props} formatValue={guarani} />)
    rerender(<ChartCanvas {...props} series={[{ name: 'S', data: [1] }]} formatValue={(value) => `$${value}`} />)
    expect(created).toHaveLength(1)
    // El formateador nuevo se usa sin recrear el gráfico.
    expect(lastConfig().options.scales.y.ticks.callback(5)).toBe('$5')

    rerender(<ChartCanvas {...props} series={[{ name: 'S', data: [2] }]} />)
    expect(created).toHaveLength(2)
    expect(created[0].destroy).toHaveBeenCalledTimes(1)

    unmount()
    expect(created[1].destroy).toHaveBeenCalledTimes(1)
  })

  it('se vuelve a dibujar al cambiar el tema', async () => {
    render(<ChartCanvas type="bar" label="X" labels={['a']} series={[{ name: 'S', data: [1] }]} />)
    expect(created).toHaveLength(1)

    await act(async () => {
      document.documentElement.setAttribute('data-bs-theme', 'dark')
      await Promise.resolve()
    })
    expect(created).toHaveLength(2)
    expect(created[0].destroy).toHaveBeenCalledTimes(1)
    document.documentElement.removeAttribute('data-bs-theme')
  })
})
