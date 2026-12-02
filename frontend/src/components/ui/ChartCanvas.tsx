import { useEffect, useRef, useState } from 'react'
import {
  ArcElement,
  BarController,
  BarElement,
  CategoryScale,
  Chart as ChartJS,
  DoughnutController,
  Legend,
  LinearScale,
  Tooltip,
  type ChartConfiguration,
} from 'chart.js'
import type { ChartProps } from '@/components/ui/Chart'
import { buildConfig, readTheme } from '@/components/ui/chartConfig'

// Solo lo que usan los reportes: el resto de Chart.js queda fuera del paquete.
ChartJS.register(BarController, BarElement, CategoryScale, LinearScale, DoughnutController, ArcElement, Tooltip, Legend)

const defaultFormat = new Intl.NumberFormat('es-PY', { maximumFractionDigits: 2 })

/** Cambia cuando el usuario cambia tema, color principal o tipografía (atributos `data-bs-*` de `<html>`). */
function useThemeVersion(): number {
  const [version, setVersion] = useState(0)
  useEffect(() => {
    const observer = new MutationObserver(() => setVersion((value) => value + 1))
    observer.observe(document.documentElement, {
      attributes: true,
      attributeFilter: ['data-bs-theme', 'data-bs-theme-primary', 'data-bs-theme-base', 'data-bs-theme-font', 'data-bs-theme-radius'],
    })
    return () => observer.disconnect()
  }, [])
  return version
}

/** Canvas de Chart.js. Se carga en diferido desde `Chart.tsx`. */
export default function ChartCanvas(props: ChartProps) {
  const { label, height = 280 } = props
  const canvasRef = useRef<HTMLCanvasElement>(null)
  const propsRef = useRef(props)
  const themeVersion = useThemeVersion()

  // Los reportes pasan arrays y formateadores nuevos en cada render: se leen por referencia y el gráfico se recrea
  // solo cuando cambian los datos (dataKey) o el tema.
  useEffect(() => {
    propsRef.current = props
  })

  const dataKey = JSON.stringify([props.type, props.labels, props.series, props.integer, props.colorPerBar])
  useEffect(() => {
    if (!canvasRef.current) return
    const theme = readTheme()
    ChartJS.defaults.font.family = theme.font
    const format = (value: number) => {
      const custom = propsRef.current.formatValue
      return custom ? custom(value) : defaultFormat.format(value)
    }
    const chart = new ChartJS(canvasRef.current, buildConfig(propsRef.current, theme, format) as ChartConfiguration)
    return () => chart.destroy()
  }, [dataKey, themeVersion])

  return (
    <div style={{ position: 'relative', height }}>
      <canvas ref={canvasRef} role="img" aria-label={label} />
    </div>
  )
}
