# D-293 · Seventh-day Adventist organisations: connect to the church's official organisation master list

**Date:** 2026-12-22  
**Status:** in force

**Question:** the owner asked that WebMS-Intra, especially through the church type of organisation (ChurchMS), can use https://orgmast.adventist.info/ for Seventh-day Adventist organisations. The pilot installation is one.

**Answer:** yes. The connection looks up and confirms an organisation's official details (name, number, address, and where it sits in the church: church, conference, union, division) and also shows the wider structure to members as an "Our place in the church" page. Only organisation data is ever sent or read; nothing about members. The owner gave the service's public list addresses (organisation structure for the current period, divisions, unions and conferences, countries, all institutions, educational institutions) and its description at `/swagger`; no key was said to be needed. Details found are offered to an administrator to accept; nothing is changed silently. It is its own on/off connection, named in `OutsideServices` and on the privacy pages, available only to church-type organisations that choose it.

**Rules out:** sending any member's details; applying changes without an administrator accepting them; assuming the service's terms without reading them.

**Where:** to be planned in `.claude-work/plan-orgmast.md`. Part of the 1.6.0 update unless the plan shows it must wait.
