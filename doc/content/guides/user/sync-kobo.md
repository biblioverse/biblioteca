---
weight: 7
title: Sync Kobo Devices
---

It is possible to sync your Kobo devices with Biblioteca.

{{% steps %}}

### Create a static shelf

Create a new [static shelf](/biblioteca/guides/user/shelf) on your profile. And add some books in it.

### Create a new Kobo device

Go to the "My Profile" page on the Kobo Settings tab and click on the "Create new Kobo device" button.

### Follow the configuration instructions

Follow the instructions on the kobo device page in biblioteca.

You will need to plug your kobo device to your computer and edit a configuration file.
The lines to edit and the values to enter are detailed in the app.

### Sync the Kobo device

Once the configuration file is edited, unmount your kobo device and click on the "Sync" button on the kobo device.

### Read and sync again

Read your books on the Kobo device and sync it again to update your progress on Biblioteca.

{{% /steps %}}

## Which books are synced

- **EPUB** books.
- **Comics** (CBZ, CBR, CB7, CBT): Kobo devices only sync EPUB files, so each comic is converted to an EPUB with one image
  per page when the device downloads it. Your file does not change. Images keep their size and quality, except WebP ones,
  which the devices do not know: they become JPEG, and the download takes longer to start. Mangas marked as read from right
  to left in their `ComicInfo.xml` file keep that direction.

PDF and MOBI books are not synced. Comics are often large: check the free space of the device before you add a whole series
to a synced shelf.
