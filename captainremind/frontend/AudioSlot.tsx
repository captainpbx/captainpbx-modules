import type { ComponentProps } from 'react';
import { AudioSlot as SharedAudioSlot } from '@captaincore/ui';

export { seedPromptLibrary, type PromptOption } from '@captaincore/ui';

/** Captain Remind's audio parts use the shared editor, with Remind's "listen" endpoint. */
export function AudioSlot(p: Omit<ComponentProps<typeof SharedAudioSlot>, 'speakUrl'>) {
  return <SharedAudioSlot {...p} speakUrl="/api/v1/captainremind/speak" />;
}
