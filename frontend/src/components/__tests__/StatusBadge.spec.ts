import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import StatusBadge from '../StatusBadge.vue'

describe('StatusBadge', () => {
  it('renders its label with the tone class', () => {
    const wrapper = mount(StatusBadge, { props: { tone: 'warn' }, slots: { default: 'Needs assignment' } })
    expect(wrapper.text()).toBe('Needs assignment')
    expect(wrapper.classes()).toContain('warn')
  })
})
