import { describe, it, expect, beforeEach, vi } from 'vitest'
import { setActivePinia, createPinia } from 'pinia'

const api = vi.hoisted(() => ({
  get: vi.fn(),
  post: vi.fn(),
  defaults: { headers: { common: {} as Record<string, string> } },
}))

vi.mock('@/services/api', () => ({ default: api }))
vi.mock('vue-router', () => ({ useRouter: () => ({ push: vi.fn() }) }))

import { useAuthStore } from '../auth'

describe('Auth Store user', () => {
  beforeEach(() => {
    localStorage.clear()
    api.get.mockReset()
    api.post.mockReset()
    setActivePinia(createPinia())
  })

  it('has no user until one is loaded (no hard-coded user 1)', () => {
    expect(useAuthStore().user).toBeNull()
  })

  it('takes the user from the login response', async () => {
    api.post.mockResolvedValue({ data: { token: 't', user: { id: 4, name: 'Admin' } } })
    const store = useAuthStore()
    await store.login('secret')
    expect(store.user).toEqual({ id: 4, name: 'Admin' })
  })

  it('loads the user from /me after a reload', async () => {
    localStorage.setItem('token', 't')
    api.get.mockResolvedValue({ data: { id: 4, name: 'Admin' } })
    const store = useAuthStore()
    await expect(store.fetchUser()).resolves.toEqual({ id: 4, name: 'Admin' })
    expect(api.get).toHaveBeenCalledWith('/me')
  })

  it('does not call /me without a token', async () => {
    const store = useAuthStore()
    await expect(store.fetchUser()).resolves.toBeNull()
    expect(api.get).not.toHaveBeenCalled()
  })
})
