import { router, useForm } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, ImagePlus, Trash2 } from 'lucide-react';
import { useRef } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import imageRoutes from '@/routes/business/products/images';

export type ProductImage = {
    id: string;
    url: string;
    thumb_url: string;
    width: number;
    height: number;
};

const MAX_IMAGES = 5;

/**
 * PRD-01, ADR 0020: up to five images of a saved product. Each upload is
 * sent on its own and re-encoded by the server; the first image is the one
 * the till button can show. Changes save at once, apart from the form.
 */
export function ProductImages({
    productId,
    productName,
    images,
}: {
    productId: string;
    productName: string;
    images: ProductImage[];
}) {
    const { t } = useTrans();
    const input = useRef<HTMLInputElement>(null);
    const upload = useForm<{ image: File | null }>({ image: null });

    const send = (file: File): void => {
        upload.transform(() => ({ image: file }));
        upload.post(imageRoutes.store.url(productId), {
            forceFormData: true,
            preserveScroll: true,
            onFinish: () => {
                if (input.current) {
                    input.current.value = '';
                }
            },
        });
    };

    const move = (from: number, to: number): void => {
        const ids = images.map((image) => image.id);
        [ids[from], ids[to]] = [ids[to], ids[from]];
        router.put(
            imageRoutes.order.url(productId),
            { ids },
            { preserveScroll: true },
        );
    };

    return (
        <div className="space-y-3" data-test="product-images">
            <div className="flex flex-wrap gap-3">
                {images.map((image, i) => (
                    <figure
                        key={image.id}
                        className="w-32 space-y-1"
                        data-test="product-image"
                    >
                        <a href={image.url} target="_blank" rel="noreferrer">
                            <img
                                src={image.thumb_url}
                                alt={t('backoffice.products.image_alt', {
                                    number: i + 1,
                                    name: productName,
                                })}
                                className="aspect-square w-32 rounded-md border object-cover"
                            />
                        </a>
                        <div className="flex justify-between">
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                disabled={i === 0}
                                aria-label={t('backoffice.products.move_left')}
                                onClick={() => move(i, i - 1)}
                            >
                                <ChevronLeft />
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                aria-label={t(
                                    'backoffice.products.remove_image',
                                )}
                                onClick={() =>
                                    router.delete(
                                        imageRoutes.destroy.url({
                                            product: productId,
                                            image: image.id,
                                        }),
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                <Trash2 />
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                disabled={i === images.length - 1}
                                aria-label={t('backoffice.products.move_right')}
                                onClick={() => move(i, i + 1)}
                            >
                                <ChevronRight />
                            </Button>
                        </div>
                    </figure>
                ))}
            </div>

            {images.length < MAX_IMAGES && (
                <div>
                    <input
                        ref={input}
                        type="file"
                        accept="image/jpeg,image/png,image/webp"
                        className="hidden"
                        aria-label={t('backoffice.products.add_image')}
                        onChange={(e) => {
                            const file = e.target.files?.[0];

                            if (file) {
                                send(file);
                            }
                        }}
                    />
                    <Button
                        type="button"
                        variant="outline"
                        disabled={upload.processing}
                        onClick={() => input.current?.click()}
                    >
                        {upload.processing ? <Spinner /> : <ImagePlus />}
                        {t('backoffice.products.add_image')}
                    </Button>
                </div>
            )}
            <InputError message={upload.errors.image} />
        </div>
    );
}
