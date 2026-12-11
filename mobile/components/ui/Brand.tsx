import { Image, type ImageStyle, type StyleProp } from 'react-native';

// eslint-disable-next-line @typescript-eslint/no-var-requires
const LOGO = require('../../assets/images/logo-wide.png');
// eslint-disable-next-line @typescript-eslint/no-var-requires
const MARK = require('../../assets/images/logo-mark.png');
const ASPECT = 1147 / 417; // Intrinsic dimensions of logo-wide.png.

interface LogoProps {
  /**
   * Approximate cap height of the wordmark (px). The lockup scales around it so
   * it keeps its proportions at any size.
   */
  size?: number;
  /** Kept for API compatibility — the official mark has fixed colors. */
  color?: string;
  markOnly?: boolean;
  style?: StyleProp<ImageStyle>;
}

export function BrandLogo({ size = 18, markOnly = false, style }: LogoProps) {
  const height = Math.round(size * 1.8);
  return (
    <Image
      source={markOnly ? MARK : LOGO}
      resizeMode="contain"
      accessibilityRole="image"
      accessibilityLabel="AxisOne Skip"
      style={[{ height, width: markOnly ? height : Math.round(height * ASPECT) }, style]}
    />
  );
}
