# -*- coding: utf-8 -*-
"""Generate Construction module Bangla process-flow .docx"""
from pathlib import Path

from docx import Document
from docx.enum.text import WD_ALIGN_PARAGRAPH
from docx.oxml.ns import qn
from docx.shared import Pt, RGBColor

OUT = Path(__file__).resolve().parent / "Construction_Module_Process_Flow_Bangla.docx"


def set_run_font(run, size=11, bold=False, color=None):
    run.bold = bold
    run.font.size = Pt(size)
    run.font.name = "Kalpurush"
    r = run._element.get_or_add_rPr()
    rFonts = r.get_or_add_rFonts()
    rFonts.set(qn("w:ascii"), "Calibri")
    rFonts.set(qn("w:hAnsi"), "Calibri")
    rFonts.set(qn("w:eastAsia"), "Kalpurush")
    rFonts.set(qn("w:cs"), "Kalpurush")
    if color:
        run.font.color.rgb = color


def add_heading_bn(doc, text, level=1):
    p = doc.add_heading(level=level)
    run = p.add_run(text)
    set_run_font(run, size=16 if level == 1 else 13 if level == 2 else 12, bold=True)
    return p


def add_para(doc, text, bold=False, size=11):
    p = doc.add_paragraph()
    run = p.add_run(text)
    set_run_font(run, size=size, bold=bold)
    p.paragraph_format.space_after = Pt(8)
    p.paragraph_format.line_spacing = 1.25
    return p


def add_bullets(doc, items):
    for item in items:
        p = doc.add_paragraph(style="List Bullet")
        run = p.add_run(item)
        set_run_font(run, size=11)
        p.paragraph_format.space_after = Pt(4)


def add_mono_block(doc, lines):
    for line in lines:
        p = doc.add_paragraph()
        run = p.add_run(line)
        run.font.size = Pt(9)
        run.font.name = "Consolas"
        r = run._element.get_or_add_rPr()
        rFonts = r.get_or_add_rFonts()
        rFonts.set(qn("w:ascii"), "Consolas")
        rFonts.set(qn("w:hAnsi"), "Consolas")
        p.paragraph_format.space_after = Pt(0)
        p.paragraph_format.line_spacing = 1.05


def main():
    doc = Document()
    section = doc.sections[0]
    section.top_margin = Pt(72)
    section.bottom_margin = Pt(72)
    section.left_margin = Pt(72)
    section.right_margin = Pt(72)

    title = doc.add_paragraph()
    title.alignment = WD_ALIGN_PARAGRAPH.CENTER
    run = title.add_run("CPMS — Construction মডিউল")
    set_run_font(run, size=20, bold=True, color=RGBColor(0x1A, 0x36, 0x5D))

    sub = doc.add_paragraph()
    sub.alignment = WD_ALIGN_PARAGRAPH.CENTER
    run = sub.add_run("সম্পূর্ণ প্রসেস ফ্লো ব্যাখ্যা (বাংলা)")
    set_run_font(run, size=14, bold=True)

    meta = doc.add_paragraph()
    meta.alignment = WD_ALIGN_PARAGRAPH.CENTER
    run = meta.add_run(
        "প্রজেক্ট শুরু থেকে Rental হ্যান্ডওভার পর্যন্ত — ধাপ আলাদা করে বর্ণনা"
    )
    set_run_font(run, size=11)

    add_heading_bn(doc, "১. সারাংশ", 1)
    add_para(
        doc,
        "Construction মডিউল নির্মাণ প্রকল্পের পুরো জীবনচক্র পরিচালনা করে: "
        "প্রজেক্ট তৈরি → সময়সূচি → BOQ/বাজেট → মালামাল → ওয়ার্ক অর্ডার ও পরিমাপ → "
        "শ্রমিক ও সাইট রিপোর্ট → মান/নিরাপত্তা → নিয়ন্ত্রণ (যন্ত্রপাতি, VO, RFI ইত্যাদি) → "
        "রিপোর্ট হাব → সম্পূর্ণ হলে Rental মডিউলে হ্যান্ডওভার।",
    )
    add_para(
        doc,
        "নীচে প্রতিটি ধাপ আলাদা করে ব্যাখ্যা করা হয়েছে। শেষে মূল প্রসেসের ASCII ফ্লোচার্টও দেওয়া আছে।",
    )

    add_heading_bn(doc, "২. মূল প্রসেস ফ্লোচার্ট (ধাপক্রম)", 1)
    add_mono_block(
        doc,
        [
            "┌─────────────────┐",
            "│ ১. প্রজেক্ট সেটআপ │",
            "│ (বিল্ডিং, স্টেকহোল্ডার,│",
            "│  অ্যাপ্রুভাল, স্ট্যাটাস)│",
            "└────────┬────────┘",
            "         ▼",
            "┌─────────────────┐",
            "│ ২. সময়সূচি      │",
            "│ (ফেজ → টাস্ক)    │",
            "└────────┬────────┘",
            "         ▼",
            "┌─────────────────┐",
            "│ ৩. BOQ ও বাজেট   │",
            "│ (আইটেম→বিল্ড→    │",
            "│  সাবমিট→অ্যাপ্রুভ)│",
            "└────────┬────────┘",
            "         ▼",
            "    ┌────┴────┐",
            "    ▼         ▼",
            "┌────────┐ ┌──────────────┐",
            "│৪. মালামাল│ │৫. ওয়ার্ক অর্ডার│",
            "│রিকুইজিশন│ │ঠিকাদার লেজার  │",
            "│কোট→PO  │ │পরিমাপ→RA বিল │",
            "│GRN→ইস্যু│ │রিটেনশন      │",
            "└────┬───┘ └──────┬───────┘",
            "     │            │",
            "     └─────┬──────┘",
            "           ▼",
            "    ┌─────┴──────┐",
            "    ▼            ▼",
            "┌─────────┐ ┌──────────────┐",
            "│৬. শ্রমিক │ │৭. সাইট রিপোর্ট│",
            "│হাজিরা→পেমেন্ট│ │খসড়া→সাবমিট│",
            "└────┬────┘ │ফটো→রিভিউ    │",
            "     │      └──────┬───────┘",
            "     └──────┬──────┘",
            "            ▼",
            "┌──────────────────┐",
            "│ ৮. মান ও নিরাপত্তা │",
            "│ পরিদর্শন / টেস্ট /  │",
            "│ NCR / স্ন্যাগ /     │",
            "│ ঘটনা              │",
            "└────────┬─────────┘",
            "         ▼",
            "┌──────────────────┐",
            "│ ৯. কন্ট্রোল হাব    │",
            "│ যন্ত্রপাতি/ভাড়া/জ্বালানি│",
            "│ VO / RFI / মিটিং  │",
            "│ ঝুঁকি / ফান্ডিং /  │",
            "│ ক্যাশফ্লো         │",
            "└────────┬─────────┘",
            "         ▼",
            "┌──────────────────┐",
            "│ ১০. রিপোর্টস হাব   │",
            "│ (ড্যাশবোর্ড সারাংশ)│",
            "└────────┬─────────┘",
            "         ▼",
            "┌──────────────────┐",
            "│ প্রজেক্ট সম্পন্ন   │",
            "│ + স্ন্যাগ ১০০% বন্ধ │",
            "└────────┬─────────┘",
            "         ▼",
            "┌──────────────────┐",
            "│ ১১. হ্যান্ডওভার    │",
            "│ → Rental (ফ্লোর/ইউনিট│",
            "│ অ্যাসেট/মিটার/DLP/  │",
            "│ WIP→Fixed Asset)  │",
            "└──────────────────┘",
        ],
    )

    # --- Stage 1 ---
    add_heading_bn(doc, "৩. ধাপ ১ — প্রজেক্ট সেটআপ", 1)
    add_para(
        doc,
        "কে করেন: যাদের construction.projects.manage পারমিশন আছে (সাধারণত Project Manager)।",
    )
    add_bullets(
        doc,
        [
            "নতুন প্রজেক্ট তৈরি: নাম, বিল্ডিং লিংক, পরিকল্পিত ফ্লোর/বেসমেন্ট/ইউনিট, তারিখ।",
            "স্টেকহোল্ডার যোগ (ক্লায়েন্ট, কনসালট্যান্ট, ঠিকাদার ইত্যাদি)।",
            "অ্যাপ্রুভাল রেকর্ড রাখা (ডিজাইন/পারমিট ইত্যাদি)।",
            "স্ট্যাটাস পরিবর্তন: planned → active → … → completed।",
            "ড্যাশবোর্ড ও প্রজেক্ট তালিকা থেকে সব হাবে যাওয়া যায়।",
        ],
    )
    add_para(
        doc,
        "ফলাফল: একটি সক্রিয় নির্মাণ প্রজেক্ট, যার সাথে বিল্ডিং ও দল সংযুক্ত।",
        bold=True,
    )

    # --- Stage 2 ---
    add_heading_bn(doc, "৪. ধাপ ২ — সময়সূচি (Schedule)", 1)
    add_para(
        doc,
        "সাইডবারে Schedule এবং প্রজেক্ট-ভিত্তিক Schedule পেজ আছে।",
    )
    add_bullets(
        doc,
        [
            "প্রজেক্টে ফেজ (Phase) তৈরি/সম্পাদনা/মুছে ফেলা।",
            "প্রতিটি ফেজের অধীনে টাস্ক যোগ, তারিখ ও অগ্রগতি আপডেট।",
            "ফেজ কমেন্ট পরিষ্কারভাবে দেখানো হয় (অপ্রয়োজনীয় UI জঞ্জাল ছাড়া)।",
        ],
    )
    add_para(doc, "ফলাফল: নির্মাণের সময়রেখা ও কাজের বিভাজন স্পষ্ট থাকে।", bold=True)

    # --- Stage 3 ---
    add_heading_bn(doc, "৫. ধাপ ৩ — BOQ ও বাজেট", 1)
    add_heading_bn(doc, "৫.১ BOQ", 2)
    add_bullets(
        doc,
        [
            "BOQ ভার্সন ও আইটেম ম্যানুয়ালি যোগ/সম্পাদনা।",
            "টেমপ্লেট ডাউনলোড → Excel ইমপোর্ট প্রিভিউ → কমিট।",
            "নতুন ভার্সন রিভাইজ; এক্সপোর্ট।",
        ],
    )
    add_heading_bn(doc, "৫.২ বাজেট", 2)
    add_bullets(
        doc,
        [
            "BOQ থেকে বাজেট বিল্ড, অথবা ম্যানুয়াল লাইন।",
            "বাজেট সাবমিট → অ্যাপ্রুভ / রিওপেন।",
            "বাজেট ট্রান্সফার অনুরোধ ও সিদ্ধান্ত।",
            "কস্ট অ্যালার্ট কমান্ড দিয়ে বাজেট অতিক্রম নজরদারি।",
        ],
    )
    add_para(doc, "ফলাফল: অনুমোদিত বাজেট — পরবর্তী খরচ ও ওয়ার্ক অর্ডারের ভিত্তি।", bold=True)

    # --- Stage 4 ---
    add_heading_bn(doc, "৬. ধাপ ৪ — মালামাল (Materials)", 1)
    add_para(doc, "প্রবাহ আলাদা ধাপে:")
    add_bullets(
        doc,
        [
            "রিকুইজিশন খসড়া → সাবমিট → অনুমোদন/বাতিল/বন্ধ।",
            "কোটেশন যোগ → নির্বাচন → Purchase Order তৈরি (Core Purchasing)।",
            "গ্রহণ (GRN) + ঐচ্ছিক ফটো।",
            "সাইটে ইস্যু (Material Issue)।",
        ],
    )
    add_para(
        doc,
        "ফলাফল: সাইটে প্রয়োজনীয় মালামাল অনুমোদিত পথে কেনা ও বিতরণ।",
        bold=True,
    )

    # --- Stage 5 ---
    add_heading_bn(doc, "৭. ধাপ ৫ — ওয়ার্ক অর্ডার, পরিমাপ ও ঠিকাদার", 1)
    add_bullets(
        doc,
        [
            "ওয়ার্ক অর্ডার তৈরি → সাবমিট → প্রজেক্ট ম্যানেজার সিদ্ধান্ত (অনুমোদন/প্রত্যাখ্যান)।",
            "Measurement Book: পরিমাপ রেকর্ড + ফটো → সার্টিফাই।",
            "RA বিল তৈরি → সাবমিট → rabills.approve দিয়ে সিদ্ধান্ত।",
            "কাজ সম্পন্ন, রিটেনশন রিলিজ।",
            "Contractors লেজার: প্রজেক্ট ও গ্লোবাল তালিকা থেকে ঠিকাদার হিসাব দেখা।",
        ],
    )
    add_para(doc, "ফলাফল: ঠিকাদার কাজ পরিমাপিত ও বিল পরিশোধযোগ্য অবস্থায় থাকে।", bold=True)

    # --- Stage 6 ---
    add_heading_bn(doc, "৮. ধাপ ৬ — শ্রমিক (Labour)", 1)
    add_bullets(
        doc,
        [
            "শ্রমিক রেজিস্টার।",
            "দৈনিক হাজিরা।",
            "পেমেন্ট প্রিভিউ → পেমেন্ট তৈরি → পরিশোধ (স্বাক্ষর/ফটো সংযুক্তি)।",
            "বাতিল করা যায় প্রয়োজনে।",
        ],
    )
    add_para(doc, "ফলাফল: সাইট শ্রম খরচ ও হাজিরা নথিভুক্ত।", bold=True)

    # --- Stage 7 ---
    add_heading_bn(doc, "৯. ধাপ ৭ — দৈনিক সাইট রিপোর্ট", 1)
    add_bullets(
        doc,
        [
            "রিপোর্ট তৈরি/সম্পাদনা (খসড়া)।",
            "মোবাইল ক্যামেরা দিয়ে সাইট ফটো (capture=environment)।",
            "সাবমিট → রিভিউয়ার পর্যালোচনা।",
        ],
    )
    add_para(doc, "ফলাফল: দৈনিক অগ্রগতি ও সাইট অবস্থার প্রমাণসহ রেকর্ড।", bold=True)

    # --- Stage 8 ---
    add_heading_bn(doc, "১০. ধাপ ৮ — মান, নিরাপত্তা ও স্ন্যাগ", 1)
    add_bullets(
        doc,
        [
            "পরিদর্শন (Inspection): তৈরি → সম্পন্ন → অনুমোদন / বাতিল।",
            "ম্যাটেরিয়াল টেস্ট: রেজিস্টার → ফলাফল।",
            "NCR খোলা ও আপডেট।",
            "সেফটি ইনসিডেন্ট লগ।",
            "স্ন্যাগ: খোলা → কাজ → বন্ধ (before/after ফটো)। হ্যান্ডওভারের আগে স্ন্যাগ ১০০% বন্ধ বাধ্যতামূলক।",
        ],
    )
    add_para(doc, "ফলাফল: মান নিশ্চিতকরণ ও হ্যান্ডওভারের যোগ্যতা।", bold=True)

    # --- Stage 9 ---
    add_heading_bn(doc, "১১. ধাপ ৯ — কন্ট্রোল হাব", 1)
    add_bullets(
        doc,
        [
            "যন্ত্রপাতি রেজিস্টার ও ব্যবহার (usage) লগ।",
            "ভাড়া সেটেলমেন্ট: মাস-ভিত্তিক হিসাব = ক্যালেন্ডার মাসের সংখ্যা × মাসিক রেট।",
            "ডিফল্ট জ্বালানি রেট কনফিগ (CONS_FUEL_RATE) — হাবে প্রিফিল।",
            "Variation Order (VO): অনুরোধ → সিদ্ধান্ত।",
            "RFI: প্রশ্ন → উত্তর।",
            "মিটিং নোট, ঝুঁকি রেজিস্টার, ফান্ডিং সোর্স, ক্যাশফ্লো প্ল্যান।",
        ],
    )
    add_para(doc, "ফলাফল: প্রজেক্ট নিয়ন্ত্রণ ও খরচ/ঝুঁকি দৃশ্যমান।", bold=True)

    # --- Stage 10 ---
    add_heading_bn(doc, "১২. ধাপ ১০ — রিপোর্টস হাব", 1)
    add_bullets(
        doc,
        [
            "সাইডবারে Reports মেনু (construction.reports.view)।",
            "সব প্রজেক্টের সারাংশ হাব → নির্দিষ্ট প্রজেক্ট রিপোর্টে যাওয়া (বাজেট ট্যাবসহ)।",
            "অ্যাকাউন্ট্যান্টসহ যাদের রিপোর্ট দেখার অনুমতি আছে তারা প্রবেশ করতে পারে।",
        ],
    )
    add_para(doc, "ফলাফল: এক জায়গা থেকে নির্মাণ রিপোর্টিং।", bold=True)

    # --- Stage 11 ---
    add_heading_bn(doc, "১৩. ধাপ ১১ — হ্যান্ডওভার (Rental-এ হস্তান্তর)", 1)
    add_para(doc, "পূর্বশর্ত (readiness চেক):")
    add_bullets(
        doc,
        [
            "প্রজেক্ট স্ট্যাটাস completed।",
            "সব স্ন্যাগ বন্ধ (১০০%)।",
            "বিল্ডিং লিংকড।",
            "আগে হ্যান্ডওভার হয়নি।",
            "ইউজার কনফার্ম চেকলিস্ট।",
        ],
    )
    add_para(doc, "হ্যান্ডওভারের সময় যা হয়:")
    add_bullets(
        doc,
        [
            "ফ্লোর/ইউনিট তৈরি (ঐচ্ছিক)।",
            "মিটার তৈরি (ঐচ্ছিক)।",
            "অ্যাসেট রেজিস্টার।",
            "DLP সময়সীমা ও ভেন্ডর।",
            "নির্মাণ খরচ / WIP → Fixed Asset লেজার এন্ট্রি।",
            "HandoverLog সংরক্ষণ ও ProjectHandedOver ইভেন্ট।",
        ],
    )
    add_para(
        doc,
        "ফলাফল: বিল্ডিং Rental অপারেশনের জন্য প্রস্তুত; Construction চক্র শেষ।",
        bold=True,
    )

    # --- Parallel note ---
    add_heading_bn(doc, "১৪. সমান্তরাল কাজ (একসাথে চলতে পারে)", 1)
    add_para(
        doc,
        "ধাপ ৪–৯ অনেক সময় একসাথে চলে। যেমন: মালামাল আনতে আনতে ওয়ার্ক অর্ডার চলতে পারে; "
        "প্রতিদিন সাইট রিপোর্ট ও হাজিরা হয়; মান পরিদর্শন নির্মাণের মাঝেই হয়। "
        "শুধু হ্যান্ডওভারের আগে স্ট্যাটাস completed ও স্ন্যাগ বন্ধ বাধ্যতামূলক গেট।",
    )

    # --- Golden path ---
    add_heading_bn(doc, "১৫. গোল্ডেন পাথ (স্বয়ংক্রিয় স্মোক টেস্ট)", 1)
    add_para(
        doc,
        "GoldenPathSmokeTest প্রজেক্ট তৈরি থেকে হ্যান্ডওভার পর্যন্ত HTTP ধাপগুলো একসঙ্গে যাচাই করে — "
        "যাতে মূল প্রবাহ ভেঙে না যায়।",
    )

    # --- Permissions ---
    add_heading_bn(doc, "১৬. প্রধান পারমিশন গেট", 1)
    add_bullets(
        doc,
        [
            "projects.view / projects.manage",
            "boq.manage, budget.view / budget.approve",
            "materials.view / materials.manage (+ Core purchasing)",
            "workorders.view / workorders.manage, measurements.record / certify, rabills.approve",
            "labour.view / labour.manage",
            "sitereport.fill / sitereport.review",
            "quality.manage, planning.manage",
            "reports.view, handover.perform",
        ],
    )

    # --- Closing ---
    add_heading_bn(doc, "১৭. উপসংহার", 1)
    add_para(
        doc,
        "Construction মডিউল একটি সম্পূর্ণ নির্মাণ-থেকে-হস্তান্তর প্রসেস। "
        "প্রতিটি ধাপ আলাদা স্ক্রিন/হাব ও পারমিশন দিয়ে আলাদা করা; "
        "একসাথে কাজ করতে পারে; শেষে Rental মডিউলে নিরাপদ হ্যান্ডওভার দিয়ে চক্র শেষ হয়।",
    )

    doc.save(OUT)
    print(f"Wrote {OUT}")


if __name__ == "__main__":
    main()
