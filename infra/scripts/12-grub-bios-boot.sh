#!/bin/bash
# Boot repair for a provider's Debian template that can stop booting. Idempotent: safe to re-run. On any other disk layout
# (another template, UEFI, a container) it changes nothing and says why.
#
# Problem, seen on a provider's Debian 13 template in 2026: the disk is GPT without a BIOS boot partition, so GRUB was
# installed with blocklists. The MBR can then point at a stale copy of GRUB's core.img lying in the filesystem's FREE space,
# not at the real /boot/grub/i386-pc/core.img. Once the filesystem reuses those blocks, the machine hangs at "GRUB _".
#
# Fix: create a BIOS boot partition (type EF02) in the unused gap, sectors 34-2047, and run grub-install so
# core.img is embedded there. The filesystem partition (start 2048) is not touched.
#
# Modes (detected):
# - rescue: booted from the provider's rescue system, the machine's own disk is /dev/vdb; grub-install runs in a chroot.
# - live:   a running host, disk /dev/vda.
# Before changing anything it saves the first 2048 sectors, the last 33 sectors and a GPT backup under
# /root/grub-fix-backup-<time>/ on the target filesystem.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive

sec() { printf '\n--- %s ---\n' "$1"; }

if [ -b /dev/vdb ] && [ "$(blockdev --getsize64 /dev/vda)" -lt 10000000000 ]; then
  mode=rescue; DISK=/dev/vdb
else
  mode=live
  if systemd-detect-virt --quiet --container; then echo "a container has no boot loader: nothing to do"; exit 0; fi
  if [ -d /sys/firmware/efi ]; then echo "this host boots through UEFI: nothing to do"; exit 0; fi
  DISK=/dev/$(lsblk -ndo PKNAME "$(findmnt -no SOURCE /)" 2>/dev/null | head -n1)
fi
PART=${DISK}1
echo "mode: $mode  disk: $DISK"

# other <why>: not the layout this script repairs. Rescue mode was started on purpose, so there it is an error.
other() {
  if [ "$mode" = rescue ]; then echo "ABORT: $1" >&2; exit 1; fi
  echo "$1: not the template this repairs, left alone"
  # The same weakness can exist elsewhere: GPT, BIOS boot, and nowhere to embed GRUB.
  if [ "$(blkid -o value -s PTTYPE "$DISK" 2>/dev/null)" = gpt ] \
    && ! grep -qi 21686148-6449-6e6f-744e-656564454649 <<< "$(lsblk -nro PARTTYPE "$DISK" 2>/dev/null)"; then
    echo "WARNING: this disk is GPT without a BIOS boot partition; GRUB may stop booting one day. Ask the provider."
  fi
  exit 0
}

sec "checks"
[ -b "$DISK" ] && [ -b "$PART" ] || other "the root filesystem isn't on the first partition of a plain disk"
label=$(blkid -o value -s PTTYPE "$DISK")
[ "$label" = gpt ] || other "$DISK has a '$label' partition table"
part1_start=$(cat "/sys/class/block/$(basename "$PART")/start")
[ "$part1_start" = 2048 ] || other "$PART starts at sector $part1_start"
[ "$(blkid -s LABEL -o value "$PART")" = root ] || other "$PART isn't labelled root"

if ! command -v sgdisk >/dev/null 2>&1; then
  apt-get -q update
  apt-get -q -y --no-install-recommends install gdisk
fi

if [ "$mode" = rescue ]; then
  ROOT=/mnt/nn-root
  mkdir -p "$ROOT"
  mountpoint -q "$ROOT" || mount "$PART" "$ROOT"
else
  ROOT=""
fi

pointer() { dd if="$DISK" bs=1 skip=92 count=8 2>/dev/null | od -A n -t u8 | tr -d ' '; }
bios_part=$(sgdisk -p "$DISK" | awk '$6=="EF02" && !n++ {print $1}')
before=$(pointer)
echo "MBR points to LBA $before; BIOS boot partition: ${bios_part:-none}"

if [ -n "$bios_part" ] && [ "$before" = "$(sgdisk -i "$bios_part" "$DISK" | awk '/First sector/{print $3}')" ]; then
  echo "already fixed: GRUB is embedded in the BIOS boot partition"
else
  sec "backup"
  backup="$ROOT/root/grub-fix-backup-$(date -u +%Y%m%d-%H%M%S)"
  install -d -m 700 "$backup"
  dd if="$DISK" of="$backup/first-2048-sectors.img" bs=512 count=2048 status=none
  total=$(blockdev --getsz "$DISK")
  dd if="$DISK" of="$backup/last-33-sectors.img" bs=512 skip=$((total - 33)) count=33 status=none
  sgdisk --backup="$backup/gpt.sgdisk" "$DISK" >/dev/null
  echo "saved to ${backup#$ROOT} (on the server's own filesystem)"

  sec "BIOS boot partition"
  if [ -z "$bios_part" ]; then
    sgdisk -a 1 -n 2:34:2047 -t 2:EF02 -c 2:"BIOS boot" "$DISK"
    partx -a -n 2 "$DISK" 2>/dev/null || partx -u "$DISK" 2>/dev/null || true
  fi
  sgdisk -p "$DISK" | tail -n 3

  sec "grub-install"
  if [ "$mode" = rescue ]; then
    for d in dev proc sys run; do mountpoint -q "$ROOT/$d" || mount --bind "/$d" "$ROOT/$d"; done
    chroot "$ROOT" grub-install --target=i386-pc "$DISK"
    for d in run sys proc dev; do umount "$ROOT/$d"; done
  else
    grub-install --target=i386-pc "$DISK"
    echo "grub-pc grub-pc/install_devices multiselect $DISK" | debconf-set-selections
  fi
fi

sec "verify"
after=$(pointer)
bios_start=$(sgdisk -i "$(sgdisk -p "$DISK" | awk '$6=="EF02" && !n++ {print $1}')" "$DISK" | awk '/First sector/{print $3}')
echo "MBR now points to LBA $after (BIOS boot partition starts at $bios_start)"
first=$(dd if="$DISK" bs=512 skip="$after" count=1 2>/dev/null | od -A n -t x1 -N 4 | tr -d ' ')
echo "first bytes there: $first (GRUB diskboot starts with 5256be..)"
if [ "$after" != "$bios_start" ] || [ "${first:0:6}" != 5256be ]; then
  echo "VERIFY FAILED: do not reboot; the backup is in /root/grub-fix-backup-*" >&2
  [ "$mode" = rescue ] && umount "$ROOT" || true
  exit 1
fi

[ "$mode" = rescue ] && umount "$ROOT"
echo; echo "=== boot loader fixed on $DISK ($mode) ==="
