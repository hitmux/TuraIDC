import { SITE_URL, absoluteUrl } from "../i18n";
import type { LocaleEntry } from "../i18n";
import { CONTACT_MAIL, REPO_URL } from "./site";

/**
 * JSON-LD is emitted inside a raw script element by Astro. JSON.stringify
 * alone does not prevent a value containing </script> from closing that
 * element, so escape HTML-significant characters while keeping valid JSON.
 */
export function serializeJsonLd(value: unknown): string {
  return (JSON.stringify(value) ?? "")
    .replaceAll("<", "\\u003c")
    .replaceAll(">", "\\u003e")
    .replaceAll("&", "\\u0026")
    .replaceAll("\u2028", "\\u2028")
    .replaceAll("\u2029", "\\u2029");
}

/**
 * 结构化数据与页面可见内容同源：FAQ 直接取当前语言的 FAQ 数据，
 * offers 取定价卡片的真实数值，避免结构化数据和正文两套口径。
 */
export function buildJsonLd(entry: LocaleEntry) {
  const { messages } = entry;
  const offers = messages.pricing.plans.map((plan) => ({
    "@type": "Offer",
    name: plan.name,
    price: plan.price,
    priceCurrency: "CNY",
    description: plan.license,
  }));

  return {
    "@context": "https://schema.org",
    "@graph": [
      {
        "@type": "Organization",
        name: "TuraIDC",
        alternateName: "图拉云",
        url: `${SITE_URL}/`,
        logo: `${SITE_URL}/turaidc-logo.png`,
        email: CONTACT_MAIL,
        sameAs: [REPO_URL],
      },
      {
        "@type": "SoftwareApplication",
        name: "TuraIDC",
        applicationCategory: "BusinessApplication",
        operatingSystem: "Linux",
        url: absoluteUrl(entry),
        inLanguage: entry.htmlLang,
        description: messages.meta.description,
        license: "https://www.gnu.org/licenses/agpl-3.0.html",
        codeRepository: REPO_URL,
        programmingLanguage: ["PHP", "TypeScript", "Vue"],
        offers,
      },
      {
        "@type": "FAQPage",
        inLanguage: entry.htmlLang,
        mainEntity: messages.faq.items.map((item) => ({
          "@type": "Question",
          name: item.q,
          acceptedAnswer: { "@type": "Answer", text: item.a },
        })),
      },
    ],
  };
}
