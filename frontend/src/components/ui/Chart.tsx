import { lazy, Suspense } from 'react'
import { LoadingState } from '@/components/ui/States'

// Chart.js se carga recién cuando una pantalla muestra un gráfico.
const ChartCanvas = lazy(() => import('@/components/ui/ChartCanvas'))

export interface ChartSeries {
  name: string
  data: number[]
}

export interface ChartProps {
  /** `donut` usa solo la primera serie: un valor por etiqueta. */
  type: 'bar' | 'horizontalBar' | 'donut'
  /** Texto para lectores de pantalla (el canvas no tiene texto propio). */
  label: string
  labels: string[]
  series: ChartSeries[]
  /** Formato de los valores en el eje y en el tooltip (p. ej. guaraníes). */
  formatValue?: (value: number) => string
  /** Solo marcas enteras en el eje de valores (cantidades). */
  integer?: boolean
  /** Un color por barra en lugar de uno por serie. */
  colorPerBar?: boolean
  height?: number
}

/**
 * Gráfico de Chart.js (MIT) con el estilo de Tabler: colores del tema, fuente, grilla punteada y tooltip oscuro.
 * La interfaz no expone tipos de la librería, así los reportes no dependen de ella.
 */
export function Chart(props: ChartProps) {
  return (
    <Suspense fallback={<LoadingState label="Cargando gráfico…" />}>
      <ChartCanvas {...props} />
    </Suspense>
  )
}
