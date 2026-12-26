import { createApp } from 'vue'
import ReadEbook from './ReadEbook.js'

// EPUB reader (templates/book/reader-files-epub.html.twig): the options come from data attributes
const element = document.getElementById('vue-book-reader')
const data = element.dataset
createApp(ReadEbook, {
    file: data.file,
    percent: data.percent,
    progressionUrl: data.progressionUrl,
    backUrl: data.backUrl,
    title: data.title,
    subtitle: data.subtitle,
    bookId: data.bookId,
    nextUrl: data.nextUrl,
    labels: JSON.parse(data.labels),
}).mount(element)
