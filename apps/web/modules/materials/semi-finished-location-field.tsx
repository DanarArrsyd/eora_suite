'use client';

import { useQuery } from '@tanstack/react-query';
import { Field, Select, useText } from '@eora/ui';
import { queryAll } from '@/modules/master/source';
import { materialsText } from './text';

export function SemiFinishedLocationField({ plantId, value, onValueChange }: { plantId: string; value: string; onValueChange: (id: string) => void }) {
  const tx = useText(materialsText);
  const locations = useQuery({
    queryKey: ['master', 'core.locations', 'semi-finished', plantId],
    queryFn: ({ signal }) =>
      queryAll<{ id: string; code: string; name: string }>('core.locations', { plantId, locationType: 'RM_WAREHOUSE', status: 'ACTIVE' }, signal, 'code'),
  });

  return (
    <Field label={tx.semiFinishedDestination} required>
      {(control) => (
        <Select
          {...control}
          value={value}
          onValueChange={onValueChange}
          placeholder={locations.isPending ? tx.loadingLocations : locations.isError ? tx.locationsNotLoaded : tx.chooseMaterialsLocation}
          options={(locations.data ?? []).map((location) => ({ value: location.id, label: `${location.code} · ${location.name}` }))}
        />
      )}
    </Field>
  );
}
