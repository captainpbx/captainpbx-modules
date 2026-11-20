import { type PointerEvent as ReactPointerEvent } from 'react';
import { useT } from '@captaincore/i18n';

export type TileResizeAxis = 'x' | 'y' | 'xy';

type Props = {
  onResize: (event: ReactPointerEvent<HTMLSpanElement>, axis: TileResizeAxis) => void;
};

export function TileResizeHandles({ onResize }: Props) {
  const t = useT('portal');
  return (
    <>
      <span
        className="portal-tile-resize portal-tile-resize--e"
        role="slider"
        aria-label={t('tile.resize_width')}
        onPointerDown={(event) => onResize(event, 'x')}
      />
      <span
        className="portal-tile-resize portal-tile-resize--s"
        role="slider"
        aria-label={t('tile.resize_height')}
        onPointerDown={(event) => onResize(event, 'y')}
      />
      <span
        className="portal-tile-resize portal-tile-resize--se"
        role="slider"
        aria-label={t('tile.resize')}
        onPointerDown={(event) => onResize(event, 'xy')}
      />
    </>
  );
}
