export interface ChatUser {
  id: string
  name: string
}

interface MemberLike {
  id: string
  phone?: string | null
}

interface AuthUserLike {
  id: number | string
  name: string
}

/**
 * The dashboard user as seen in one chat. Ids stay strings: reactions are keyed by them
 * (`MessageStatusController::addReaction` validates `user_id` as a string).
 * - the chat member with phone "me" (direct chats key it "me", group members carry the user id)
 * - else the logged-in user from /api/me
 * - else no id yet: callers must not send anything on the user's behalf
 */
export function resolveChatUser(members: MemberLike[], authUser: AuthUserLike | null): ChatUser {
  const me = members.find(m => m.phone === 'me')
  if (me) return { id: me.id, name: 'You' }
  if (authUser && authUser.id !== null && authUser.id !== undefined && String(authUser.id) !== '') {
    return { id: String(authUser.id), name: authUser.name }
  }
  return { id: '', name: '' }
}
