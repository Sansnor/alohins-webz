/* ============================================
   KAMPANJE
   Slås av automatisk i nettleseren når `endsAt` passeres —
   ingen ny build nødvendig.
   ============================================ */

export const campaign = {
  name: 'Julerabatt',
  discountPercent: 50,
  /** Første øyeblikk kampanjen IKKE gjelder (dvs. t.o.m. 6. januar, norsk tid) */
  endsAt: '2027-01-07T00:00:00+01:00',
  endsLabel: 'til og med 6. januar',
};

export const salePrice = (price: number) =>
  Math.round(price * (1 - campaign.discountPercent / 100));

/** 16900 → "16 900" (hardt mellomrom, så tallet aldri brytes over to linjer) */
export const formatPrice = (price: number) =>
  String(price).replace(/\B(?=(\d{3})+$)/g, '\u00A0');
