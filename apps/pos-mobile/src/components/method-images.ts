import type { ImageSourcePropType } from 'react-native';
import ecocash from '../../assets/methods/ecocash.png';
import type { MethodImage } from '../till/method-logos';

/**
 * The brand logos that ship with the app, about 96 dp wide at 1x, 2x and 3x
 * (Metro picks the copy for the screen). Each name in METHOD_IMAGES needs
 * its import and line here; the type makes a missing one fail `types:check`.
 */
export const methodImages: Readonly<Record<MethodImage, ImageSourcePropType>> =
    {
        ecocash,
    };

/** Width over height, so a logo is never stretched. */
export const methodImageRatio: Readonly<Record<MethodImage, number>> = {
    ecocash: 288 / 82,
};
