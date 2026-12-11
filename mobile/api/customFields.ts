import { api } from './client';
import type { ApiEnvelope, CustomFieldDefinition } from '@/types/api';

type RawDefinition = Omit<CustomFieldDefinition, 'config' | 'required' | 'is_active'> & {
  config: string | CustomFieldDefinition['config'] | unknown[] | null;
  required: boolean | number;
  is_active: boolean | number;
};

function normalize(row: RawDefinition): CustomFieldDefinition {
  let config: CustomFieldDefinition['config'] = null;
  if (typeof row.config === 'string') {
    try {
      const parsed = row.config ? JSON.parse(row.config) : null;
      config = parsed && typeof parsed === 'object' && !Array.isArray(parsed)
        ? (parsed as CustomFieldDefinition['config'])
        : null;
    } catch {
      config = null;
    }
  } else if (row.config && typeof row.config === 'object' && !Array.isArray(row.config)) {
    config = row.config as CustomFieldDefinition['config'];
  }

  return {
    ...row,
    config,
    required: !!row.required,
    is_active: !!row.is_active,
  };
}

/**
 * Active definitions, optionally filtered to one entity-type, sorted for
 * display. Use the result to label/format an entity's `custom_fields`.
 */
export const listCustomFieldDefinitions = (
  entityType?: string,
): Promise<CustomFieldDefinition[]> =>
  api
    .get<ApiEnvelope<RawDefinition[]>>('/api/v1/custom-fields')
    .then((r) =>
      r.data.data
        .map(normalize)
        .filter((d) => d.is_active && (!entityType || d.entity_type === entityType))
        .sort((a, b) => a.position - b.position || a.id - b.id),
    );
