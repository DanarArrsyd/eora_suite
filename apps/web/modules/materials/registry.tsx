'use client';

import { TextScreen } from '@/modules/master/master-screen';
import { MaterialIssueScreen, MaterialReturnScreen } from './flow';
import { IncomingScreen } from './incoming';
import { ReturnToSenderScreen } from './return-to-sender';
import { inboundSchedule, incomingRelease, materialLots, rmReceipts } from './resources';
import { materialsText } from './text';

/** Materials → Receiving, Issue & Return and Lots (doc 32 §1.3, §1.5; doc 33 §1.3): receipts, incoming release, issue, return, lots. */
export function MaterialsScreen({ item }: { item: string }) {
  if (item === 'incoming') return <IncomingScreen />;
  if (item === 'rm-receipts') return <TextScreen texts={materialsText} config={rmReceipts} />;
  if (item === 'inbound-schedule') return <TextScreen texts={materialsText} config={inboundSchedule} />;
  if (item === 'incoming-release') return <TextScreen texts={materialsText} config={incomingRelease} />;
  if (item === 'material-lots') return <TextScreen texts={materialsText} config={materialLots} />;
  if (item === 'material-issue') return <MaterialIssueScreen />;
  if (item === 'material-return') return <MaterialReturnScreen />;
  if (item === 'return-to-sender') return <ReturnToSenderScreen />;
  return null;
}
