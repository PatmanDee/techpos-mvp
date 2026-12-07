import InputError from '@/components/input-error';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';

export type Tile = {
    colour: string | null;
    shape: 'square' | 'round';
    image: boolean;
};

/**
 * The palette keys the server accepts (App\Domain\Catalogue\Tile), mapped to
 * Tailwind classes. Written out in full so Tailwind keeps them.
 */
const SWATCHES: Record<string, string> = {
    slate: 'bg-slate-500',
    red: 'bg-red-500',
    orange: 'bg-orange-500',
    amber: 'bg-amber-500',
    yellow: 'bg-yellow-400',
    lime: 'bg-lime-500',
    green: 'bg-green-600',
    teal: 'bg-teal-500',
    sky: 'bg-sky-500',
    blue: 'bg-blue-600',
    violet: 'bg-violet-500',
    pink: 'bg-pink-500',
};

/**
 * PRD-15, ADR 0020: the product's button on the till: a colour (or plain)
 * and a shape, or its first image, with a preview.
 */
export function TilePicker({
    tile,
    colours,
    name,
    imageUrl,
    errors,
    onChange,
}: {
    tile: Tile;
    colours: string[];
    name: string;
    /** The first image's thumbnail, when the product has one. */
    imageUrl: string | null;
    errors: Record<string, string | undefined>;
    onChange: (tile: Tile) => void;
}) {
    const { t } = useTrans();
    const showImage = tile.image && imageUrl !== null;
    const shape = tile.shape === 'round' ? 'rounded-full' : 'rounded-lg';

    return (
        <div className="flex flex-wrap items-start gap-8" data-test="tile">
            <div
                className={cn(
                    'flex size-24 shrink-0 items-center justify-center overflow-hidden border p-2 text-center text-xs font-medium',
                    shape,
                    showImage
                        ? 'bg-muted'
                        : tile.colour
                          ? `${SWATCHES[tile.colour]} text-white`
                          : 'bg-muted text-foreground',
                )}
                aria-hidden
            >
                {showImage ? (
                    <img
                        src={imageUrl}
                        alt=""
                        className={cn('size-full object-cover', shape)}
                    />
                ) : (
                    <span className="line-clamp-3">{name || '…'}</span>
                )}
            </div>

            <div className="space-y-4">
                <fieldset className="space-y-2">
                    <legend className="text-sm font-medium">
                        {t('backoffice.products.tile_colour')}
                    </legend>
                    <div className="flex flex-wrap gap-2">
                        <button
                            type="button"
                            aria-pressed={tile.colour === null}
                            aria-label={t('backoffice.products.tile_plain')}
                            title={t('backoffice.products.tile_plain')}
                            className={cn(
                                'size-8 rounded-md border bg-muted',
                                tile.colour === null &&
                                    'ring-2 ring-ring ring-offset-2',
                            )}
                            onClick={() => onChange({ ...tile, colour: null })}
                        />
                        {colours.map((colour) => (
                            <button
                                key={colour}
                                type="button"
                                aria-pressed={tile.colour === colour}
                                aria-label={colour}
                                title={colour}
                                className={cn(
                                    'size-8 rounded-md',
                                    SWATCHES[colour],
                                    tile.colour === colour &&
                                        'ring-2 ring-ring ring-offset-2',
                                )}
                                onClick={() => onChange({ ...tile, colour })}
                            />
                        ))}
                    </div>
                    <InputError message={errors['tile.colour']} />
                </fieldset>

                <fieldset className="space-y-2">
                    <legend className="text-sm font-medium">
                        {t('backoffice.products.tile_shape')}
                    </legend>
                    <div className="flex gap-6 text-sm">
                        {(['square', 'round'] as const).map((value) => (
                            <label
                                key={value}
                                className="flex items-center gap-2"
                            >
                                <input
                                    type="radio"
                                    name="tile-shape"
                                    checked={tile.shape === value}
                                    onChange={() =>
                                        onChange({ ...tile, shape: value })
                                    }
                                />
                                {t(`backoffice.products.shape_${value}`)}
                            </label>
                        ))}
                    </div>
                    <InputError message={errors['tile.shape']} />
                </fieldset>

                <div className="space-y-1">
                    <div className="flex items-center gap-2">
                        <Checkbox
                            id="tile-image"
                            checked={tile.image}
                            disabled={imageUrl === null}
                            onCheckedChange={(checked) =>
                                onChange({ ...tile, image: checked === true })
                            }
                        />
                        <Label htmlFor="tile-image">
                            {t('backoffice.products.tile_image')}
                        </Label>
                    </div>
                    {imageUrl === null && (
                        <p className="text-xs text-muted-foreground">
                            {t('backoffice.products.tile_image_needs')}
                        </p>
                    )}
                    <InputError message={errors['tile.image']} />
                </div>
            </div>
        </div>
    );
}
