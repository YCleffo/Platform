const conversations = {
  workspace: ['universal-chat', 'universal-chat-room'],
  student: ['education-student-messages', 'education-student-thread'],
  teacher: ['education-messages', 'education-thread'],
} as const;

export type ChatSurface = keyof typeof conversations;

/** Family conversations are scoped to one child and use the portal's thread query. */
export function chatLocation(
  surface: ChatSurface | { child: string; organization: string },
  roomId?: string | null,
  messageId?: string | null,
) {
  const query = messageId && roomId ? { messageId } : {};
  if (typeof surface === 'object') {
    return {
      name: 'education-parent-messages',
      query: { ...surface, thread: roomId || undefined, ...query },
    };
  }
  const [rooms, thread] = conversations[surface];
  return roomId ? { name: thread, params: { id: roomId }, query } : { name: rooms };
}
