import { AxiosError, AxiosHeaders, type AxiosResponse } from 'axios'
import { describe, expect, it } from 'vitest'
import { errorMessage, fieldErrors } from '@/lib/api'

function failed(status: number, data: unknown = {}): AxiosError {
  const config = { headers: new AxiosHeaders() }
  const response = { status, data, statusText: '', headers: {}, config } as AxiosResponse
  return new AxiosError('failed', 'ERR_BAD_RESPONSE', config, null, response)
}

describe('error messages', () => {
  it('puts each validation message under its field', () => {
    const e = failed(422, { message: 'x', errors: { owner_id: ['Pick an owner.'], pin: ['Bad PIN.', 'Taken.'] } })
    expect(fieldErrors(e, { owner_id: 'owner' })).toEqual({ owner: 'Pick an owner.', pin: 'Bad PIN.' })
    expect(errorMessage(e)).toBe('Pick an owner.')
  })

  it('has no field errors for other failures', () => {
    expect(fieldErrors(failed(403))).toEqual({})
    expect(fieldErrors(new Error('x'))).toEqual({})
  })

  it('explains failures in plain language', () => {
    expect(errorMessage(failed(403))).toContain('Your role does not allow this')
    expect(errorMessage(failed(419))).toContain('session expired')
    expect(errorMessage(failed(503))).toContain('server had a problem')
    expect(errorMessage(new AxiosError('Network Error', 'ERR_NETWORK'))).toContain('could not be reached')
    expect(errorMessage(new Error('x'), 'Fallback.')).toBe('Fallback.')
  })
})
