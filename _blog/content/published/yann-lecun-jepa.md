---
id: 219
title: Yann LeCun Is a Great Salesman and I Fell for It
subtitle: What I misunderstood about JEPA and you probably did too
slug: yann-lecun-jepa
date: 2026-12-22 09:30
status: public
categories:
  - Notes
tags: []
---

TIL Yann LeCun is a great salesman and I fell for it. 😅

I’ve watched several of his talks about why LLMs are a dead end, why they’ll never lead to AGI and why we need a fundamentally different architecture.

All this time I thought he was proposing an alternative to transformers.

Turns out JEPA uses transformers. 😂

I was sufficiently surprised that I went back and checked several of his interviews to see if I had simply misunderstood him.

Apparently I’m in good company. Even NVIDIA’s chief scientist Bill Dally seemed to have the same impression at GTC 2025. A viewer in another interview explicitly asked how his proposed replacement for transformers worked.

In both cases LeCun readily clarified that JEPA can use transformers. Interestingly, that’s a clarification he doesn’t seem particularly eager to volunteer unless pressed.

The premise behind JEPA is surprisingly simple. Instead of predicting the next token or the pixels of the next video frame, you predict an abstract representation of what comes next.

If I push a glass off a table, you can predict it’ll fall and probably shatter without predicting where every little piece will end up.

Makes perfect sense.

I think it’s a great idea. I also think it’s a fairly incremental advancement. 

And it will not get us to AGI any more than the LLMs he's criticizing will.

We need to revisit much more fundamental assumptions about how intelligence works. 

That’s what I’ve been exploring with my own experimental AI project, Million Minds (MiMi), borrowing ideas from biological brains down to the underlying computational mechanisms.

I have considerably less evidence that my approach will work but at least when I say I’m exploring an alternative to LLMs, I actually mean it.
