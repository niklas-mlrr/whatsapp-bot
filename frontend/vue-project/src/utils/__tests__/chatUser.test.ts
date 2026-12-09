import { describe, it, expect } from 'vitest'
import { resolveChatUser } from '../chatUser'

describe('resolveChatUser', () => {
  const authUser = { id: 4, name: 'Admin' }

  it('uses the member with phone "me" (direct chats key it "me")', () => {
    const members = [
      { id: '491701234567', phone: '491701234567@s.whatsapp.net' },
      { id: 'me', phone: 'me' },
    ]
    expect(resolveChatUser(members, authUser)).toEqual({ id: 'me', name: 'You' })
  })

  it('falls back to the logged-in user, as a string id', () => {
    const members = [{ id: '12', phone: '+491701234567' }]
    expect(resolveChatUser(members, authUser)).toEqual({ id: '4', name: 'Admin' })
  })

  it('never falls back to user 1 when the logged-in user is unknown', () => {
    expect(resolveChatUser([], null)).toEqual({ id: '', name: '' })
  })
})
