'use client';

import * as React from 'react';
import { Modal, ModalBody, ModalContent, useText } from '@eora/ui';
import { ApiError, setCodePrompt } from './api';
import { CodeForm } from './code-form';
import { useSessionActions } from './session';
import { authText } from './text';

/**
 * Asks for a fresh code when an action wants one at most 15 minutes old (D-151, D-158). `call()` opens it on
 * 403 STEP_UP_REQUIRED and sends the same request again once the code is accepted, so no screen handles this itself.
 * Cancelling gives the screen the original refusal. Requests refused together share one question.
 */
export function StepUpPrompt() {
  const tx = useText(authText);
  const { verifyCode } = useSessionActions();
  const [answer, setAnswer] = React.useState<((ok: boolean) => void) | null>(null);

  React.useEffect(() => {
    let open: Promise<boolean> | null = null;
    let settle: ((ok: boolean) => void) | undefined;
    setCodePrompt(() => {
      open ??= new Promise<boolean>((resolve) => {
        settle = resolve;
        setAnswer(() => resolve);
      }).finally(() => {
        open = null;
      });
      return open;
    });
    return () => {
      setCodePrompt(null);
      settle?.(false); // signed out while asking: the waiting action gets its refusal
    };
  }, []);

  const close = (ok: boolean) => {
    answer?.(ok);
    setAnswer(null);
  };
  return (
    <Modal open={answer !== null} onOpenChange={(o) => (o ? undefined : close(false))}>
      <ModalContent title={tx.enterCode} className="max-w-sm">
        <ModalBody>
          <CodeForm
            submitLabel={tx.continue}
            onCancel={() => close(false)}
            onCode={async (code) => {
              try {
                await verifyCode.mutateAsync(code);
              } catch (e) {
                if (!(e instanceof ApiError && e.status === 401)) throw e;
                close(false); // the session is over: the sign-in page takes it from here
                return;
              }
              close(true);
            }}
          />
        </ModalBody>
      </ModalContent>
    </Modal>
  );
}
