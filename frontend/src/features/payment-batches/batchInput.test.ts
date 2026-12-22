import { describe, expect, it } from 'vitest'
import { batchInvoiceIds, paymentBatchInput, type BatchForm } from '@/features/payment-batches/batchInput'

const form = (changes: Partial<BatchForm> = {}): BatchForm => ({
  clientId: 7,
  method: 'transfer',
  batchDate: '2026-12-10',
  reference: ' 123456 ',
  bank: '',
  transferAmount: '1500000',
  notes: '',
  amounts: { 11: '1000000', 12: '', 13: '500000' },
  invoiceOrder: [13, 12, 11],
  withholdings: [],
  ...changes,
})

describe('paymentBatchInput', () => {
  it('manda solo las facturas con cobro, en el orden de la pantalla', () => {
    expect(paymentBatchInput(form())).toEqual({
      client_id: 7,
      method: 'transfer',
      batch_date: '2026-12-10',
      reference: '123456',
      bank: null,
      transfer_amount: 1500000,
      notes: null,
      payments: [
        { invoice_id: 13, amount: 500000 },
        { invoice_id: 11, amount: 1000000 },
      ],
      withholdings: [],
    })
  })

  it('arma las retenciones con el id de la factura numérico', () => {
    const body = paymentBatchInput(
      form({
        withholdings: [
          { key: 1, invoiceId: '11', tax: 'vat', amount: '30000', certificateNumber: ' 001-001-0000001 ', certificateStampNumber: '12345678', withholdingDate: '2026-12-10' },
        ],
      }),
    )
    expect(body.withholdings).toEqual([
      { invoice_id: 11, tax: 'vat', amount: 30000, certificate_number: '001-001-0000001', certificate_stamp_number: '12345678', withholding_date: '2026-12-10' },
    ])
  })

  it('con la marca del remanente manda credit_remainder; sin la marca, no la manda (COB-07)', () => {
    expect(paymentBatchInput(form({ creditRemainder: true, amounts: {} }))).toMatchObject({ payments: [], credit_remainder: true })
    expect(paymentBatchInput(form())).not.toHaveProperty('credit_remainder')
  })

  it('el índice de cada cobro es el de los errores payments.N', () => {
    expect(batchInvoiceIds(form())).toEqual([13, 11])
    expect(batchInvoiceIds(form({ amounts: { 12: ' ' } }))).toEqual([])
  })
})
