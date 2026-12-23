-- Conteo del volumen de un taller para VAL-06 (P-5 de docs/diseno-val.md).
--
-- Solo lectura: una transacción READ ONLY con COUNT, MIN y MAX, sin nombres de personas (solo cantidades y fechas).
-- La salida se puede compartir. Es liviana: se puede correr sobre la base en uso del taller.
--
-- Uso, en el servidor, desde `current/backend` (DB_USERNAME y DB_CENTRAL_DATABASE salen del .env; la contraseña la
-- pide mysql):
--   U=$(grep '^DB_USERNAME=' .env | cut -d= -f2 | tr -d '"')
--   C=$(grep '^DB_CENTRAL_DATABASE=' .env | cut -d= -f2 | tr -d '"'); C=${C:-synctaller_central}
--   mysql -u "$U" -p -t -e "SELECT id, \`database\` FROM \`$C\`.tenants"      # la base de cada taller
--   mysql -u "$U" -p -t <base del taller> < tests/Manual/receivables_volume_count.sql
--
-- Cada fila es una métrica. Las de facturas, cobros, notas, retenciones y saldos a favor son lo que carga
-- ReportService::receivables; las de órdenes, recepciones y siniestros dan el ritmo del taller para proyectar
-- el volumen cuando todavía no factura en la app.

SET SESSION TRANSACTION READ ONLY;
START TRANSACTION READ ONLY;

SELECT metric AS metrica, value AS valor FROM (
    SELECT 01 AS ord, 'clientes' AS metric, CAST(COUNT(*) AS CHAR) AS value FROM clients
    UNION ALL SELECT 02, 'aseguradoras', CAST(COUNT(*) AS CHAR) FROM insurers
    UNION ALL SELECT 03, 'aseguradoras con cliente asociado', CAST(COUNT(client_id) AS CHAR) FROM insurers
    UNION ALL SELECT 04, 'vehiculos', CAST(COUNT(*) AS CHAR) FROM vehicles
    UNION ALL SELECT 05, 'recepciones', CAST(COUNT(*) AS CHAR) FROM receptions
    UNION ALL SELECT 06, 'primera recepcion', CAST(MIN(created_at) AS CHAR) FROM receptions
    UNION ALL SELECT 07, 'ultima recepcion', CAST(MAX(created_at) AS CHAR) FROM receptions
    UNION ALL SELECT 08, 'presupuestos', CAST(COUNT(*) AS CHAR) FROM budgets
    UNION ALL SELECT 09, 'ordenes de trabajo', CAST(COUNT(*) AS CHAR) FROM work_orders
    UNION ALL SELECT 10, 'ordenes de trabajo completadas', CAST(COUNT(*) AS CHAR) FROM work_orders WHERE status = 'completed'
    UNION ALL SELECT 11, 'siniestros', CAST(COUNT(*) AS CHAR) FROM claims
    UNION ALL SELECT 12, 'facturas en borrador', CAST(COUNT(*) AS CHAR) FROM invoices WHERE status = 'draft'
    UNION ALL SELECT 13, 'facturas emitidas', CAST(COUNT(*) AS CHAR) FROM invoices WHERE status = 'issued'
    UNION ALL SELECT 14, 'facturas anuladas', CAST(COUNT(*) AS CHAR) FROM invoices WHERE status = 'cancelled'
    UNION ALL SELECT 15, 'facturas emitidas a aseguradoras', CAST(COUNT(*) AS CHAR) FROM invoices
        WHERE status = 'issued' AND client_id IN (SELECT client_id FROM insurers WHERE client_id IS NOT NULL)
    UNION ALL SELECT 16, 'facturas emitidas de anticipo', CAST(COUNT(*) AS CHAR) FROM invoices WHERE status = 'issued' AND kind = 'advance'
    UNION ALL SELECT 17, 'clientes con facturas emitidas', CAST(COUNT(DISTINCT client_id) AS CHAR) FROM invoices WHERE status = 'issued'
    UNION ALL SELECT 18, 'maximo de facturas emitidas de un cliente', CAST(COALESCE(MAX(n), 0) AS CHAR) FROM (
        SELECT COUNT(*) AS n FROM invoices WHERE status = 'issued' GROUP BY client_id) AS por_cliente
    UNION ALL SELECT 19, 'primera factura emitida', CAST(MIN(issue_date) AS CHAR) FROM invoices WHERE status = 'issued'
    UNION ALL SELECT 20, 'ultima factura emitida', CAST(MAX(issue_date) AS CHAR) FROM invoices WHERE status = 'issued'
    UNION ALL SELECT 21, 'lineas de facturas emitidas', CAST(COUNT(*) AS CHAR) FROM invoice_items
        WHERE invoice_id IN (SELECT id FROM invoices WHERE status = 'issued')
    UNION ALL SELECT 22, 'cobros registrados', CAST(COUNT(*) AS CHAR) FROM payments WHERE status = 'registered'
    UNION ALL SELECT 23, 'cobros anulados', CAST(COUNT(*) AS CHAR) FROM payments WHERE status = 'cancelled'
    UNION ALL SELECT 24, 'notas de credito', CAST(COUNT(*) AS CHAR) FROM invoice_credit_notes
    UNION ALL SELECT 25, 'retenciones', CAST(COUNT(*) AS CHAR) FROM invoice_withholdings
    UNION ALL SELECT 26, 'saldos a favor', CAST(COUNT(*) AS CHAR) FROM client_credits
    UNION ALL SELECT 27, 'aplicaciones de saldos a favor', CAST(COUNT(*) AS CHAR) FROM client_credit_applications
    UNION ALL SELECT 28, 'lotes de pago', CAST(COUNT(*) AS CHAR) FROM payment_batches
) AS conteo
ORDER BY ord;

COMMIT;
