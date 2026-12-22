'use client';

import * as React from 'react';
import { Bookmark, ChevronDown, Plus, Trash2, Users } from 'lucide-react';
import {
  Button,
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
  Field,
  Input,
  Modal,
  ModalBody,
  ModalClose,
  ModalContent,
  ModalFooter,
  useText,
} from '@eora/ui';
import type { SavedView } from './types';
import { patternsText } from '../text';

type Props = {
  views: SavedView[];
  onApply: (view: SavedView) => void;
  /** Persists the current filters as a personal view (server-side in production). */
  onSave: (name: string) => Promise<void> | void;
  /** Removes one of the user's own views; without it the menu offers no delete. */
  onDelete?: (view: SavedView) => Promise<void> | void;
};

/** Saved views: my views, shared views, "Save current view…" and delete (EORA-COMPONENT-STANDARDS §4). */
export function SavedViewsMenu({ views, onApply, onSave, onDelete }: Props) {
  const tx = useText(patternsText);
  const [saveOpen, setSaveOpen] = React.useState(false);
  const mine = views.filter((v) => v.scope === 'mine');
  const shared = views.filter((v) => v.scope === 'shared');
  return (
    <>
      <DropdownMenu modal={false}>
        <DropdownMenuTrigger asChild>
          <Button aria-label={tx.savedViews}>
            <Bookmark aria-hidden="true" />
            <span className="max-md:hidden">{tx.views}</span>
            <ChevronDown aria-hidden="true" />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="start" className="w-64">
          <DropdownMenuLabel>{tx.myViews}</DropdownMenuLabel>
          {mine.length ? (
            mine.map((v) => (
              <DropdownMenuItem key={v.id} onSelect={() => onApply(v)}>
                <Bookmark aria-hidden="true" />
                {v.name}
              </DropdownMenuItem>
            ))
          ) : (
            <p className="m-0 px-3 py-1.5 text-[13px] text-ink-2">{tx.noViews}</p>
          )}
          {shared.length ? (
            <>
              <DropdownMenuLabel>{tx.shared}</DropdownMenuLabel>
              {shared.map((v) => (
                <DropdownMenuItem key={v.id} onSelect={() => onApply(v)}>
                  <Users aria-hidden="true" />
                  <span className="min-w-0 flex-1 truncate">{v.name}</span>
                  {v.sharedWith ? <span className="text-xs text-ink-2">{v.sharedWith}</span> : null}
                </DropdownMenuItem>
              ))}
            </>
          ) : null}
          <DropdownMenuSeparator />
          <DropdownMenuItem onSelect={() => setSaveOpen(true)}>
            <Plus aria-hidden="true" />
            {tx.saveViewMenu}
          </DropdownMenuItem>
          {onDelete && mine.length ? (
            <>
              <DropdownMenuSeparator />
              <DropdownMenuLabel>{tx.deleteAView}</DropdownMenuLabel>
              {mine.map((v) => (
                <DropdownMenuItem key={`delete-${v.id}`} onSelect={() => onDelete(v)}>
                  <Trash2 aria-hidden="true" />
                  <span className="min-w-0 flex-1 truncate">{tx.deleteView(v.name)}</span>
                </DropdownMenuItem>
              ))}
            </>
          ) : null}
        </DropdownMenuContent>
      </DropdownMenu>
      <SaveViewDialog open={saveOpen} onOpenChange={setSaveOpen} onSave={onSave} />
    </>
  );
}

function SaveViewDialog({ open, onOpenChange, onSave }: { open: boolean; onOpenChange: (v: boolean) => void; onSave: Props['onSave'] }) {
  const tx = useText(patternsText);
  const [name, setName] = React.useState('');
  const [error, setError] = React.useState<string>();
  const [busy, setBusy] = React.useState(false);
  const submit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!name.trim()) {
      setError(tx.nameView);
      return;
    }
    setBusy(true);
    try {
      await onSave(name.trim());
      setName('');
      setError(undefined);
      onOpenChange(false);
    } catch {
      setError(tx.viewNotSaved);
    } finally {
      setBusy(false);
    }
  };
  return (
    <Modal open={open} onOpenChange={onOpenChange}>
      <ModalContent title={tx.saveCurrentView} closeLabel={tx.close}>
        <form onSubmit={submit} noValidate className="flex min-h-0 flex-1 flex-col">
          <ModalBody className="flex flex-col gap-4">
            <p className="m-0 text-[13.5px] text-ink-2">{tx.viewKeeps}</p>
            <Field label={tx.viewName} required error={error}>
              {(c) => <Input {...c} value={name} maxLength={60} autoFocus onChange={(e) => setName(e.target.value)} />}
            </Field>
          </ModalBody>
          <ModalFooter>
            <ModalClose asChild>
              <Button>{tx.cancel}</Button>
            </ModalClose>
            <Button type="submit" variant="primary" disabled={busy}>
              {tx.saveView}
            </Button>
          </ModalFooter>
        </form>
      </ModalContent>
    </Modal>
  );
}
